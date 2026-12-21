<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;

use function array_diff_key;
use function array_flip;
use function array_intersect_key;
use function array_map;
use function count;
use function is_string;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strrpos;
use function substr;

/**
 * @internal
 *
 * This produces a graph of probably assignments inside a loop
 *
 * With this map we can calculate how many times the loop analysis must
 * be run before all variables have the correct types
 */
final class AssignmentMapVisitor extends PhpParser\NodeVisitorAbstract
{
    /**
     * @var array<string, array<string, bool>>
     */
    private array $assignment_map = [];

    /**
     * The variables defined otherwise than by an assignment (foreach, catch, static, global, reference): the
     * passes the loop analysis needs are counted from the assignments only
     *
     * @var array<string, true>
     */
    private array $defined_var_ids = [];

    /**
     * The variables whose value goes into another one (by an assignment, a foreach or a reference) or that a
     * condition reads, where they may still hold what the previous iteration left in them: read before the loop
     * assigns them, or through a reference
     *
     * @var array<string, true>
     */
    private array $feeding_var_ids = [];

    /**
     * The variables assigned, incremented, unset or iterated by reference: a call doesn't change the type of the
     * variables it is given other than by an assertion, which holds on the next iteration too
     *
     * @var array<string, true>
     */
    private array $written_var_ids = [];

    /**
     * The variables assigned the result of `|`, `&` or `^` (`$a |= $b`, `$a = $a | $b`)
     *
     * @var array<string, true>
     */
    private array $bitwise_var_ids = [];

    /**
     * The variables given to a call, which may write them through a by-reference parameter
     *
     * @var array<string, true>
     */
    private array $by_ref_arg_var_ids = [];

    /**
     * The expression statements of the loop body, evaluated on every iteration that gets to them
     *
     * @var array<int, true>
     */
    private array $statement_expr_ids = [];

    /**
     * The conditions of the loop itself, evaluated before its body
     *
     * @var array<int, true>
     */
    private array $loop_condition_ids = [];

    /**
     * The variables an expression statement of the loop body has overwritten so far
     *
     * @var array<string, true>
     */
    private array $overwritten_var_ids = [];

    /**
     * The variables the loop itself writes, and the ones it binds by reference
     *
     * @var array<string, true>
     */
    private array $loop_written_var_ids = [];

    /**
     * The variables the loop itself assigns or defines a value to (excluding unset())
     *
     * @var array<string, true>
     */
    private array $loop_value_written_var_ids = [];

    private int $function_like_depth = 0;

    /**
     * The depth of the functions and methods, which don't share `$this` with the loop
     */
    private int $own_this_depth = 0;

    /**
     * @param bool $collects_feeding_var_ids whether getFeedingVarIds() is needed: collecting them reads every
     *                                       condition, assignment and call again
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ?string $this_class_name,
        private readonly bool $collects_feeding_var_ids = false,
        private readonly ?self $outer_visitor = null,
    ) {
    }

    /**
     * @param array<PhpParser\Node> $nodes
     * @return null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function beforeTraverse(array $nodes): ?array
    {
        if ($this->outer_visitor === null && $this->collects_feeding_var_ids) {
            $before_body = true;

            foreach ($nodes as $node) {
                if ($node instanceof PhpParser\Node\Stmt\Expression) {
                    $this->statement_expr_ids[spl_object_id($node->expr)] = true;
                }

                // the loop gives its conditions first, then its statements, then what `for` evaluates after them
                if ($node instanceof PhpParser\Node\Stmt) {
                    $before_body = false;
                } elseif ($before_body) {
                    $this->loop_condition_ids[spl_object_id($node)] = true;
                }
            }
        }

        return null;
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof PhpParser\Node\FunctionLike) {
            ++$this->function_like_depth;

            if (!$node instanceof PhpParser\Node\Expr\Closure
                && !$node instanceof PhpParser\Node\Expr\ArrowFunction
            ) {
                ++$this->own_this_depth;
            }

            return null;
        }

        // a condition is checked with what the variables it reads hold: when the last pass changes one the previous
        // iteration left in it (`if ($previous === 'body')`, `$previous === 'body' && print($line)`), the condition
        // is checked again with it
        // (an assignment as a condition of the loop reads its right side only, which the assignment adds below)
        if ($this->collects_feeding_var_ids) {
            $conditions = $node instanceof PhpParser\Node\Expr
                && !$node instanceof PhpParser\Node\Expr\Assign
                && isset($this->loop_condition_ids[spl_object_id($node)])
                    ? [$node]
                    : self::getConditions($node);

            if ($conditions) {
                $this->addFeedingVarIds($this->getReadVarIds($conditions));
            }
        }

        if ($node instanceof PhpParser\Node\Expr\AssignRef) {
            $right_var_id = ExpressionIdentifier::getRootVarId($node->expr, $this->this_class_name);

            // written through the reference
            if ($right_var_id !== null) {
                $this->addLoopWrittenVarId($right_var_id);
            }

            foreach ($this->getAssignedRootVarIds($node->var) as $var_id) {
                $this->addDefinedVarId($var_id);

                // what is written to either of them goes into the other one
                if ($right_var_id !== null && $right_var_id !== $var_id) {
                    $this->feeding_var_ids[$right_var_id] = true;
                    $this->feeding_var_ids[$var_id] = true;
                }
            }

            return null;
        }

        if ($node instanceof PhpParser\Node\Expr\Assign) {
            $right_var_id = ExpressionIdentifier::getRootVarId($node->expr, $this->this_class_name);

            $left_var_ids = $this->getAssignedRootVarIds($node->var);

            // `$a = [$b]`, `$a[$k] = 1`, `[$a, $b] = [$b, $c]`
            $read_var_ids = $this->collects_feeding_var_ids ? $this->getReadVarIds([$node->expr, $node->var]) : [];

            if ($read_var_ids
                && !$node->var instanceof PhpParser\Node\Expr\List_
                && !$node->var instanceof PhpParser\Node\Expr\Array_
            ) {
                $read_var_ids = array_diff_key($read_var_ids, array_flip($left_var_ids));
            }

            foreach ($left_var_ids as $left_var_id) {
                $this->assignment_map[$left_var_id][$right_var_id ?? 'isset'] = true;
                $this->addWrittenVarId($left_var_id);

                if ($node->expr instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr
                    || $node->expr instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
                    || $node->expr instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor
                ) {
                    $this->bitwise_var_ids[$left_var_id] = true;
                }
            }

            // what the sides change themselves (`$x = $counts['one']++`, `$a[$i++] = 1`) is in the map too
            $this->visitSides([$node->expr, $node->var]);

            // after the writes of the sides: `($p = f())->b` doesn't read the `$p->b` written before
            $this->addFeedingVarIds($read_var_ids);

            // the sides are evaluated before the variable is overwritten
            if ($this->collects_feeding_var_ids && isset($this->statement_expr_ids[spl_object_id($node)])) {
                $overwritten_var_id = $this->getPlainVarId($node->var);

                if ($overwritten_var_id !== null) {
                    $this->overwritten_var_ids[$overwritten_var_id] = true;
                }
            }

            return PhpParser\NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\PostInc
            || $node instanceof PhpParser\Node\Expr\PostDec
            || $node instanceof PhpParser\Node\Expr\PreInc
            || $node instanceof PhpParser\Node\Expr\PreDec
            || $node instanceof PhpParser\Node\Expr\AssignOp
        ) {
            $var_id = ExpressionIdentifier::getRootVarId($node->var, $this->this_class_name);

            // `$s .= ($t = $u)`, `$a[$i++]++`
            $this->visitSides(
                $node instanceof PhpParser\Node\Expr\AssignOp ? [$node->expr, $node->var] : [$node->var],
            );

            if ($this->collects_feeding_var_ids && $node instanceof PhpParser\Node\Expr\AssignOp) {
                // `$s .= $t`
                $this->addFeedingVarIds(array_diff_key(
                    $this->getReadVarIds([$node->expr, $node->var]),
                    $var_id !== null ? [$var_id => true] : [],
                ));
            }

            if ($var_id !== null) {
                $this->assignment_map[$var_id][$var_id] = true;
                $this->addWrittenVarId($var_id);

                if ($node instanceof PhpParser\Node\Expr\AssignOp\BitwiseOr
                    || $node instanceof PhpParser\Node\Expr\AssignOp\BitwiseAnd
                    || $node instanceof PhpParser\Node\Expr\AssignOp\BitwiseXor
                ) {
                    $this->bitwise_var_ids[$var_id] = true;
                }
            }

            return PhpParser\NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\CallLike && !$node->isPartialFunctionApplication()) {
            $args = $node->getArgs();

            foreach ($args as $arg) {
                $arg_var_id = ExpressionIdentifier::getRootVarId($arg->value, $this->this_class_name);

                if ($arg_var_id !== null) {
                    // left out of the map for constructors, which rarely write their arguments: the propagation
                    // passes follow such a write
                    if (!$node instanceof PhpParser\Node\Expr\New_) {
                        $this->assignment_map[$arg_var_id][$arg_var_id] = true;
                    }

                    // possibly passed by reference
                    $this->by_ref_arg_var_ids[$arg_var_id] = true;
                }
            }

            // an argument may go into another one passed by reference (`array_push($b, $c)`)
            if ($this->collects_feeding_var_ids && count($args) > 1) {
                $this->addFeedingVarIds($this->getReadVarIds(array_map(
                    static fn(PhpParser\Node\Arg $arg): PhpParser\Node\Expr => $arg->value,
                    $args,
                )));
            }
        }

        if ($node instanceof PhpParser\Node\Expr\Yield_ || $node instanceof PhpParser\Node\Expr\YieldFrom) {
            // the next iteration finds objects in them that something else holds too
            $yielded = $node instanceof PhpParser\Node\Expr\Yield_ ? [$node->key, $node->value] : [$node->expr];

            foreach ($yielded as $yielded_expr) {
                foreach ($yielded_expr !== null ? $this->getReadVarIds([$yielded_expr]) : [] as $var_id => $_) {
                    $this->assignment_map[$var_id][$var_id] = true;
                }
            }
        }

        if ($node instanceof PhpParser\Node\Expr\MethodCall) {
            $var_id = ExpressionIdentifier::getRootVarId($node->var, $this->this_class_name);

            if ($var_id !== null) {
                $this->assignment_map[$var_id]['isset'] = true;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Unset_) {
            foreach ($node->vars as $arg) {
                $arg_var_id = ExpressionIdentifier::getRootVarId($arg, $this->this_class_name);

                if ($arg_var_id !== null) {
                    $this->assignment_map[$arg_var_id][$arg_var_id] = true;
                    $this->addWrittenVarId($arg_var_id, is_unset: true);
                }
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Foreach_) {
            if ($this->collects_feeding_var_ids) {
                $this->addFeedingVarIds($this->getReadVarIds([$node->expr]));
            }

            if ($node->byRef) {
                // written through the value
                $iterated_var_id = ExpressionIdentifier::getRootVarId($node->expr, $this->this_class_name);

                if ($iterated_var_id !== null) {
                    $this->addWrittenVarId($iterated_var_id);
                }
            }

            foreach ([$node->keyVar, $node->valueVar] as $target) {
                if ($target) {
                    foreach ($this->getAssignedRootVarIds($target) as $var_id) {
                        $this->addDefinedVarId($var_id);
                    }
                }
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Catch_) {
            if ($node->var !== null && is_string($node->var->name)) {
                $this->addDefinedVarId('$' . $node->var->name);
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Static_) {
            foreach ($node->vars as $static_var) {
                if (is_string($static_var->var->name)) {
                    $this->addDefinedVarId('$' . $static_var->var->name);
                }
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Global_) {
            foreach ($node->vars as $global_var) {
                $var_id = ExpressionIdentifier::getRootVarId($global_var, $this->this_class_name);

                if ($var_id !== null) {
                    $this->addDefinedVarId($var_id);
                }
            }
        }

        return null;
    }

    /**
     * The conditions a node checks: those of a statement, a `case` or a ternary, the subject and the conditions of a
     * match, and the operands of a logical operator
     *
     * @return list<PhpParser\Node\Expr>
     * @psalm-capabilities read-props
     */
    private static function getConditions(PhpParser\Node $node): array
    {
        if ($node instanceof PhpParser\Node\Stmt\If_
            || $node instanceof PhpParser\Node\Stmt\ElseIf_
            || $node instanceof PhpParser\Node\Stmt\Switch_
            || $node instanceof PhpParser\Node\Stmt\While_
            || $node instanceof PhpParser\Node\Stmt\Do_
            || $node instanceof PhpParser\Node\Expr\Ternary
        ) {
            return [$node->cond];
        }

        if ($node instanceof PhpParser\Node\Stmt\For_) {
            return $node->cond;
        }

        if ($node instanceof PhpParser\Node\Stmt\Case_) {
            return $node->cond !== null ? [$node->cond] : [];
        }

        if ($node instanceof PhpParser\Node\Expr\Match_) {
            $conditions = [$node->cond];

            foreach ($node->arms as $arm) {
                $conditions = [...$conditions, ...$arm->conds ?? []];
            }

            return $conditions;
        }

        if ($node instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $node instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
            || $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalXor
        ) {
            return [$node->left, $node->right];
        }

        return [];
    }

    /**
     * Adds what the sides of a write change themselves, which aren't traversed as children of the write
     *
     * @param list<PhpParser\Node\Expr> $sides
     */
    private function visitSides(array $sides): void
    {
        if (self::areLeaves($sides)) {
            return;
        }

        $inner_visitor = new self($this->this_class_name, $this->collects_feeding_var_ids, $this);
        $inner_traverser = new PhpParser\NodeTraverser;
        $inner_traverser->addVisitor($inner_visitor);
        $inner_traverser->traverse($sides);

        foreach ($inner_visitor->assignment_map as $inner_var_id => $inner_depends_on) {
            $this->assignment_map[$inner_var_id] = ($this->assignment_map[$inner_var_id] ?? []) + $inner_depends_on;
        }

        $this->defined_var_ids += $inner_visitor->defined_var_ids;
        $this->feeding_var_ids += $inner_visitor->feeding_var_ids;
        $this->written_var_ids += $inner_visitor->written_var_ids;
        $this->bitwise_var_ids += $inner_visitor->bitwise_var_ids;
        $this->loop_written_var_ids += $inner_visitor->loop_written_var_ids;
        $this->loop_value_written_var_ids += $inner_visitor->loop_value_written_var_ids;
        $this->by_ref_arg_var_ids += $inner_visitor->by_ref_arg_var_ids;
    }

    /**
     * Whether the expressions are named variables, constants or literals, in which nothing writes or checks a
     * condition
     *
     * @param list<PhpParser\Node\Expr> $exprs
     * @psalm-capabilities read-props
     */
    private static function areLeaves(array $exprs): bool
    {
        foreach ($exprs as $expr) {
            if (!($expr instanceof PhpParser\Node\Expr\Variable && is_string($expr->name))
                && !($expr instanceof PhpParser\Node\Scalar
                    && !$expr instanceof PhpParser\Node\Scalar\InterpolatedString)
                && !$expr instanceof PhpParser\Node\Expr\ConstFetch
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function getAssignedRootVarIds(PhpParser\Node\Expr $target): array
    {
        if ($target instanceof PhpParser\Node\Expr\List_ || $target instanceof PhpParser\Node\Expr\Array_) {
            $var_ids = [];

            foreach ($target->items as $item) {
                if ($item) {
                    $var_ids = [...$var_ids, ...$this->getAssignedRootVarIds($item->value)];
                }
            }

            return $var_ids;
        }

        $var_id = ExpressionIdentifier::getRootVarId($target, $this->this_class_name);

        return $var_id !== null ? [$var_id] : [];
    }

    /**
     * A variable read after an expression evaluated on every iteration overwrote it holds what this iteration put in
     * it, which the same pass carries
     *
     * @param array<string, true> $read_var_ids
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addFeedingVarIds(array $read_var_ids): void
    {
        foreach ($read_var_ids as $var_id => $_) {
            if (!$this->isOverwritten($var_id)) {
                $this->feeding_var_ids[$var_id] = true;
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    private function isOverwritten(string $var_id): bool
    {
        return (isset($this->overwritten_var_ids[$var_id]) && !$this->isObjectOfPropertyWritten($var_id))
            || $this->outer_visitor?->isOverwritten($var_id);
    }

    /**
     * Whether the loop body has so far written what `$a->b` in `$a->b->c` goes through: it may be another object now
     *
     * @psalm-mutation-free
     */
    private function isObjectOfPropertyWritten(string $var_id): bool
    {
        while (($arrow = strrpos($var_id, '->')) !== false) {
            $var_id = substr($var_id, 0, $arrow);

            if (isset($this->written_var_ids[$var_id])
                || isset($this->defined_var_ids[$var_id])
                || isset($this->by_ref_arg_var_ids[$var_id])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The id of a variable or of a chain of properties; null when an offset makes it stand for several values
     */
    private function getPlainVarId(PhpParser\Node\Expr $expr): ?string
    {
        if ($expr instanceof PhpParser\Node\Expr\PropertyFetch) {
            return $expr->name instanceof PhpParser\Node\Identifier && $this->getPlainVarId($expr->var) !== null
                ? ExpressionIdentifier::getRootVarId($expr, $this->this_class_name)
                : null;
        }

        return $expr instanceof PhpParser\Node\Expr\Variable || $expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
            ? ExpressionIdentifier::getRootVarId($expr, $this->this_class_name)
            : null;
    }

    /**
     * The variables and properties the expressions read (`$this->b` in `$this->a = $this->b`)
     *
     * @param list<PhpParser\Node\Expr> $exprs
     * @return array<string, true>
     */
    private function getReadVarIds(array $exprs): array
    {
        $var_ids = [];

        foreach ((new PhpParser\NodeFinder)->find(
            $exprs,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\Variable
                || $node instanceof PhpParser\Node\Expr\PropertyFetch
                || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch,
        ) as $node) {
            if ($node instanceof PhpParser\Node\Expr\Variable) {
                if (is_string($node->name)) {
                    $var_ids['$' . $node->name] = true;
                }
            } elseif (($node instanceof PhpParser\Node\Expr\PropertyFetch
                    || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch)
                && ($var_id = ExpressionIdentifier::getRootVarId($node, $this->this_class_name)) !== null
            ) {
                $var_ids[$var_id] = true;
            }
        }

        return $var_ids;
    }

    /**
     * @return array<string, array<string, bool>>
     */
    public function getAssignmentMap(): array
    {
        return $this->assignment_map;
    }

    /**
     * The feeding variables the loop writes: only those change from one pass to the next
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    public function getFeedingVarIds(): array
    {
        return array_intersect_key(
            $this->feeding_var_ids,
            $this->written_var_ids + $this->defined_var_ids + $this->by_ref_arg_var_ids,
        );
    }

    /**
     * The variables the loop writes, not counting the calls it gives them to
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    public function getWrittenVarIds(): array
    {
        return $this->loop_written_var_ids;
    }

    /**
     * The variables the loop assigns or defines a value to, not counting unset() or calls it gives them to
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    public function getValueWrittenVarIds(): array
    {
        return $this->loop_value_written_var_ids;
    }

    /**
     * The variables given to a call, which may take them by reference
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public function getByRefArgVarIds(): array
    {
        return $this->by_ref_arg_var_ids;
    }

    /**
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public function getBitwiseVarIds(): array
    {
        return $this->bitwise_var_ids;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function leaveNode(PhpParser\Node $node): null
    {
        if ($node instanceof PhpParser\Node\FunctionLike) {
            --$this->function_like_depth;

            if (!$node instanceof PhpParser\Node\Expr\Closure
                && !$node instanceof PhpParser\Node\Expr\ArrowFunction
            ) {
                --$this->own_this_depth;
            }
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addWrittenVarId(string $var_id, bool $is_unset = false): void
    {
        $this->written_var_ids[$var_id] = true;
        $this->addLoopWrittenVarId($var_id, !$is_unset);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addDefinedVarId(string $var_id): void
    {
        $this->defined_var_ids[$var_id] = true;
        $this->addLoopWrittenVarId($var_id, true);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addLoopWrittenVarId(string $var_id, bool $assigns_value = true): void
    {
        // a function declared in the loop has its own variables, but the objects are shared, and so is `$this` with a
        // closure; a method of a class declared in the loop has its own `$this`
        if (!$this->isInFunctionLike()
            || (!$this->hasOwnThis() && (str_contains($var_id, '->') || str_contains($var_id, '::')))
            || !str_starts_with($var_id, '$')
        ) {
            $this->loop_written_var_ids[$var_id] = true;

            if ($assigns_value) {
                $this->loop_value_written_var_ids[$var_id] = true;
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    private function isInFunctionLike(): bool
    {
        return $this->function_like_depth > 0 || ($this->outer_visitor?->isInFunctionLike() ?? false);
    }

    /**
     * @psalm-mutation-free
     */
    private function hasOwnThis(): bool
    {
        return $this->own_this_depth > 0 || ($this->outer_visitor?->hasOwnThis() ?? false);
    }

    /**
     * @return array<string, true>
     */
    public function getDefinedVarIds(): array
    {
        return $this->defined_var_ids;
    }

    /**
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    public function getAssignedVarIds(): array
    {
        return array_map(static fn(array $_): bool => true, $this->assignment_map) + $this->defined_var_ids;
    }
}
