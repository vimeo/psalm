<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use Psalm\FileSource;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;

use function array_all;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_values;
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
     * What goes into each variable; the variable itself for what has no id of its own
     *
     * @var array<string, array<string, true>>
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
     * The variables read where they may still hold what the previous iteration left in them: before the loop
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
     * What is written (`$a` in `$a[$k] = 1`), which isn't read there
     *
     * @var array<int, true>
     */
    private array $written_node_ids = [];

    /**
     * The variables an expression statement of the loop body has overwritten so far
     *
     * @var array<string, true>
     */
    private array $overwritten_var_ids = [];

    /**
     * The variables overwritten where a `break`, or a `continue` of a loop around it, first leaves the loop; null
     * without one
     *
     * @var array<string, true>|null
     */
    private ?array $overwritten_var_ids_at_first_exit = null;

    /**
     * The depth of the nested loops and switches, which a `break` leaves first
     */
    private int $breakable_depth = 0;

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

    /**
     * Whether there is a call, an `include`, or a write to what has no id (`$a->{'b'} = 1`)
     */
    private bool $has_unfollowed_writes = false;

    private int $function_like_depth = 0;

    /**
     * The depth of the functions and methods, which don't share `$this` with the loop
     */
    private int $own_this_depth = 0;

    /**
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly ?string $this_class_name,
        private readonly bool $collects_feeding_var_ids,
        private readonly ?FileSource $source,
    ) {
    }

    /**
     * @param array<PhpParser\Node> $nodes of a loop: its conditions first, then its statements, then what `for`
     *                                     evaluates after them
     * @param bool $collects_feeding_var_ids whether getFeedingVarIds() is needed
     */
    public static function collect(
        array $nodes,
        ?string $this_class_name,
        bool $collects_feeding_var_ids = false,
        ?FileSource $source = null,
    ): self {
        $visitor = new self($this_class_name, $collects_feeding_var_ids, $source);

        if ($collects_feeding_var_ids) {
            foreach ($nodes as $node) {
                if ($node instanceof PhpParser\Node\Stmt\Expression) {
                    $visitor->statement_expr_ids[spl_object_id($node->expr)] = true;
                }
            }
        }

        $visitor->visit($nodes);

        return $visitor;
    }

    /**
     * @param array<PhpParser\Node> $nodes
     */
    private function visit(array $nodes): void
    {
        $traverser = new PhpParser\NodeTraverser;
        $traverser->addVisitor($this);
        $traverser->traverse($nodes);
    }

    /**
     * What the ids are built for: code of a function in the loop doesn't run in its scope
     *
     * @psalm-mutation-free
     */
    private function getSource(): ?FileSource
    {
        return $this->function_like_depth === 0 ? $this->source : null;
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

        // names, arguments, items...: nothing below is about them
        if (!$node instanceof PhpParser\Node\Expr && !$node instanceof PhpParser\Node\Stmt) {
            return null;
        }

        if ($this->collects_feeding_var_ids) {
            $this->addReadOrExit($node);
        }

        if (self::isLeftByBreak($node)) {
            ++$this->breakable_depth;
        }

        if ($node instanceof PhpParser\Node\Expr\Assign) {
            $this->addAssignment($node);

            return PhpParser\NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\AssignRef) {
            $this->addReference($node);
        } elseif ($node instanceof PhpParser\Node\Expr\PostInc
            || $node instanceof PhpParser\Node\Expr\PostDec
            || $node instanceof PhpParser\Node\Expr\PreInc
            || $node instanceof PhpParser\Node\Expr\PreDec
            || $node instanceof PhpParser\Node\Expr\AssignOp
        ) {
            $this->addChange($node);

            return PhpParser\NodeVisitor::DONT_TRAVERSE_CHILDREN;
        } elseif ($node instanceof PhpParser\Node\Expr\CallLike) {
            $this->addCall($node);
        } elseif ($node instanceof PhpParser\Node\Expr\BinaryOp\Pipe || $node instanceof PhpParser\Node\Expr\Include_) {
            // `$b |> $a->set(...)` calls the method
            $this->has_unfollowed_writes = true;
        } elseif ($node instanceof PhpParser\Node\Expr\Yield_ || $node instanceof PhpParser\Node\Expr\YieldFrom) {
            // the next iteration finds objects in them that something else holds too
            $yielded = $node instanceof PhpParser\Node\Expr\Yield_ ? [$node->key, $node->value] : [$node->expr];

            foreach ($this->getReadVarIds(array_values(array_filter($yielded))) as $var_id => $_) {
                $this->assignment_map[$var_id][$var_id] = true;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Expression) {
            // what is written only goes elsewhere where the result is used (`$b = $a++`, `$b = ($a = [$a])`)
            if ($node->expr instanceof PhpParser\Node\Expr\Assign) {
                $this->ignoreNestingInItself(
                    $node->expr->expr,
                    ExpressionIdentifier::getRootVarId($node->expr->var, $this->this_class_name, $this->getSource()),
                );
            } elseif (($node->expr instanceof PhpParser\Node\Expr\AssignOp
                    || $node->expr instanceof PhpParser\Node\Expr\PostInc
                    || $node->expr instanceof PhpParser\Node\Expr\PostDec
                    || $node->expr instanceof PhpParser\Node\Expr\PreInc
                    || $node->expr instanceof PhpParser\Node\Expr\PreDec)
                // the item of `$a[$k] .= $b` is read from the array, which other statements may write
                && !$node->expr->var instanceof PhpParser\Node\Expr\ArrayDimFetch
            ) {
                $this->addWrittenNode($node->expr->var);
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Unset_) {
            foreach ($node->vars as $var) {
                foreach ($this->getAssignedRootVarIds($var) as $var_id) {
                    $this->assignment_map[$var_id][$var_id] = true;
                    $this->addWrittenVarId($var_id, assigns_value: false);
                }
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Foreach_) {
            if ($node->byRef) {
                // written through the value
                $iterated_var_id = ExpressionIdentifier::getRootVarId(
                    $node->expr,
                    $this->this_class_name,
                    $this->getSource(),
                );

                if ($iterated_var_id !== null) {
                    $this->addWrittenVarId($iterated_var_id);
                }
            }

            $this->addDefinedVars([$node->keyVar, $node->valueVar]);
        } elseif ($node instanceof PhpParser\Node\Stmt\Catch_) {
            $this->addDefinedVars([$node->var]);
        } elseif ($node instanceof PhpParser\Node\Stmt\Static_) {
            $this->addDefinedVars(array_map(
                static fn(PhpParser\Node\StaticVar $static_var): PhpParser\Node\Expr => $static_var->var,
                $node->vars,
            ));
        } elseif ($node instanceof PhpParser\Node\Stmt\Global_) {
            $this->addDefinedVars($node->vars);
        }

        return null;
    }

    private function addReference(PhpParser\Node\Expr\AssignRef $node): void
    {
        $right_var_id = ExpressionIdentifier::getRootVarId($node->expr, $this->this_class_name, $this->getSource());

        // written through the reference
        if ($right_var_id !== null) {
            $this->addLoopWrittenVarId($right_var_id, assigns_value: true);
        }

        foreach ($this->getAssignedRootVarIds($node->var) as $var_id) {
            $this->addDefinedVarId($var_id);

            // what is written to either of them goes into the other one
            if ($right_var_id !== null && $right_var_id !== $var_id) {
                $this->feeding_var_ids[$right_var_id] = true;
                $this->feeding_var_ids[$var_id] = true;
            }
        }
    }

    private function addAssignment(PhpParser\Node\Expr\Assign $node): void
    {
        $right_var_id = ExpressionIdentifier::getRootVarId($node->expr, $this->this_class_name, $this->getSource());
        $left_var_ids = $this->getAssignedRootVarIds($node->var);
        $is_bitwise = self::isBitwise($node->expr);

        foreach ($left_var_ids as $left_var_id) {
            $this->assignment_map[$left_var_id][$right_var_id ?? $left_var_id] = true;
            $this->addWrittenVarId($left_var_id);

            if ($is_bitwise) {
                $this->bitwise_var_ids[$left_var_id] = true;
            }
        }

        // what the sides change themselves (`$x = $counts['one']++`, `$a[$i++] = 1`) is in the map too
        $this->visitSides([$node->expr, $node->var]);

        // the sides are evaluated before the variable is overwritten
        if (isset($this->statement_expr_ids[spl_object_id($node)])) {
            $overwritten_var_id = $this->getPlainVarId($node->var);

            if ($overwritten_var_id !== null) {
                $this->overwritten_var_ids[$overwritten_var_id] = true;
            }
        }
    }

    /**
     * Adds a write that reads the variable too: `$a .= $b`, `$a++`
     */
    private function addChange(
        PhpParser\Node\Expr\AssignOp
        |PhpParser\Node\Expr\PreInc
        |PhpParser\Node\Expr\PreDec
        |PhpParser\Node\Expr\PostInc
        |PhpParser\Node\Expr\PostDec $node,
    ): void {
        // `$s .= ($t = $u)`, `$a[$i++]++`
        $this->visitSides($node instanceof PhpParser\Node\Expr\AssignOp ? [$node->expr, $node->var] : [$node->var]);

        $var_ids = $this->getAssignedRootVarIds($node->var);

        foreach ($var_ids as $var_id) {
            $this->assignment_map[$var_id][$var_id] = true;
            $this->addWrittenVarId($var_id);

            if (self::isBitwise($node)) {
                $this->bitwise_var_ids[$var_id] = true;
            }
        }
    }

    private function addCall(PhpParser\Node\Expr\CallLike $node): void
    {
        // `$a->set(...)` calls nothing, but may be called where it is written (`$b |> $a->set(...)`)
        if ($node->isPartialFunctionApplication()) {
            $args = [];
        } else {
            $args = $node->getArgs();
            $this->has_unfollowed_writes = true;
        }

        $reads_names = $node instanceof PhpParser\Node\Expr\FuncCall
            && $node->name instanceof PhpParser\Node\Name
            && $node->name->toLowerString() === 'compact';

        foreach ($args as $arg) {
            if ($reads_names && $arg->value instanceof PhpParser\Node\Scalar\String_) {
                $this->addReadVarId('$' . $arg->value->value);
            }

            $arg_var_id = ExpressionIdentifier::getRootVarId($arg->value, $this->this_class_name, $this->getSource());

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

        if ($node instanceof PhpParser\Node\Expr\MethodCall
            || $node instanceof PhpParser\Node\Expr\NullsafeMethodCall
        ) {
            $var_id = ExpressionIdentifier::getRootVarId($node->var, $this->this_class_name, $this->getSource());

            if ($var_id !== null) {
                $this->assignment_map[$var_id][$var_id] = true;
            }
        }
    }

    /**
     * @param array<PhpParser\Node\Expr|null> $targets
     */
    private function addDefinedVars(array $targets): void
    {
        foreach ($targets as $target) {
            foreach ($target !== null ? $this->getAssignedRootVarIds($target) : [] as $var_id) {
                $this->addDefinedVarId($var_id);
            }
        }
    }

    /**
     * @psalm-pure
     */
    private static function isBitwise(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor
            || $expr instanceof PhpParser\Node\Expr\AssignOp\BitwiseOr
            || $expr instanceof PhpParser\Node\Expr\AssignOp\BitwiseAnd
            || $expr instanceof PhpParser\Node\Expr\AssignOp\BitwiseXor;
    }

    /**
     * @psalm-pure
     */
    private static function isLeftByBreak(PhpParser\Node $node): bool
    {
        return $node instanceof PhpParser\Node\Stmt\While_
            || $node instanceof PhpParser\Node\Stmt\Do_
            || $node instanceof PhpParser\Node\Stmt\For_
            || $node instanceof PhpParser\Node\Stmt\Foreach_
            || $node instanceof PhpParser\Node\Stmt\Switch_;
    }

    /**
     * Adds the variable a node reads, or all those a jump leaves the loop with
     */
    private function addReadOrExit(PhpParser\Node\Expr|PhpParser\Node\Stmt $node): void
    {
        if ($node instanceof PhpParser\Node\Expr\Variable
            || $node instanceof PhpParser\Node\Expr\PropertyFetch
            || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            if (isset($this->written_node_ids[spl_object_id($node)])) {
                return;
            }

            $var_id = ExpressionIdentifier::getRootVarId($node, $this->this_class_name, $this->getSource());

            if ($var_id !== null) {
                $this->addReadVarId($var_id);
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Break_ || $node instanceof PhpParser\Node\Stmt\Continue_) {
            $left = $node->num instanceof PhpParser\Node\Scalar\Int_ ? $node->num->value : 1;

            // a `continue` stays in the last loop it counts
            if ($left > $this->breakable_depth + ($node instanceof PhpParser\Node\Stmt\Continue_ ? 1 : 0)) {
                $this->overwritten_var_ids_at_first_exit ??= $this->overwritten_var_ids;
            }
        }
    }

    /**
     * A variable read after an expression evaluated on every iteration overwrote it holds what this iteration put in
     * it, which the same pass carries
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addReadVarId(string $var_id): void
    {
        if (!$this->isOverwritten($var_id)) {
            $this->feeding_var_ids[$var_id] = true;
        }
    }

    /**
     * A variable whose value only goes into its own next one (`$node = ['next' => $node]`) gets one level deeper on
     * each pass: one more would tell nothing new
     */
    private function ignoreNestingInItself(PhpParser\Node\Expr $expr, ?string $var_id): void
    {
        if ($expr instanceof PhpParser\Node\Expr\Array_) {
            foreach ($expr->items as $item) {
                $this->ignoreNestingInItself($item->value, $var_id);
            }
        } elseif ($expr instanceof PhpParser\Node\Expr\Ternary) {
            if ($expr->if) {
                $this->ignoreNestingInItself($expr->if, $var_id);
            }

            $this->ignoreNestingInItself($expr->else, $var_id);
        } elseif ($expr instanceof PhpParser\Node\Expr\Match_) {
            foreach ($expr->arms as $arm) {
                $this->ignoreNestingInItself($arm->body, $var_id);
            }
        } elseif ($expr instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Plus
        ) {
            $this->ignoreNestingInItself($expr->left, $var_id);
            $this->ignoreNestingInItself($expr->right, $var_id);
        } elseif ($var_id !== null
            && ExpressionIdentifier::getRootVarId($expr, $this->this_class_name, $this->getSource()) === $var_id
        ) {
            $this->addWrittenNode($expr);
        }
    }

    /**
     * Notes the variable or property a write targets, below its offsets
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addWrittenNode(PhpParser\Node\Expr $target): void
    {
        while ($target instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $target = $target->var;
        }

        $this->written_node_ids[spl_object_id($target)] = true;
    }

    /**
     * Adds what the sides of a write read and change themselves, which aren't traversed as children of the write
     *
     * @param list<PhpParser\Node\Expr> $sides
     */
    private function visitSides(array $sides): void
    {
        if (!self::areLeaves($sides)) {
            $this->visit($sides);
        } elseif ($this->collects_feeding_var_ids) {
            foreach ($sides as $side) {
                $this->addReadOrExit($side);
            }
        }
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
        return array_all(
            $exprs,
            static fn(PhpParser\Node\Expr $expr): bool
                => ($expr instanceof PhpParser\Node\Expr\Variable && is_string($expr->name))
                || ($expr instanceof PhpParser\Node\Scalar
                    && !$expr instanceof PhpParser\Node\Scalar\InterpolatedString)
                || $expr instanceof PhpParser\Node\Expr\ConstFetch,
        );
    }

    /**
     * The ids of what is written, a write to anything without an id being noted
     *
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

        $this->addWrittenNode($target);

        $var_id = ExpressionIdentifier::getRootVarId($target, $this->this_class_name, $this->getSource());

        if ($var_id === null) {
            $this->has_unfollowed_writes = true;

            return [];
        }

        return [$var_id];
    }

    /**
     * @psalm-mutation-free
     */
    private function isOverwritten(string $var_id): bool
    {
        return isset($this->overwritten_var_ids[$var_id]) && !$this->isObjectOfPropertyWritten($var_id);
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
                ? ExpressionIdentifier::getRootVarId($expr, $this->this_class_name, $this->getSource())
                : null;
        }

        return $expr instanceof PhpParser\Node\Expr\Variable || $expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
            ? ExpressionIdentifier::getRootVarId($expr, $this->this_class_name, $this->getSource())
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

        foreach (self::areLeaves($exprs) ? $exprs : (new PhpParser\NodeFinder)->find(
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
                && ($var_id = ExpressionIdentifier::getRootVarId(
                    $node,
                    $this->this_class_name,
                    $this->getSource(),
                )) !== null
            ) {
                $var_ids[$var_id] = true;
            }
        }

        return $var_ids;
    }

    /**
     * @return array<string, array<string, true>>
     * @psalm-mutation-free
     */
    public function getAssignmentMap(): array
    {
        return $this->assignment_map;
    }

    /**
     * Whether the code may change more than the variables of the map: a call may write properties and references, an
     * included file any variable, and `$a->{'b'} = 1` a property without an id
     *
     * @psalm-mutation-free
     */
    public function hasUnfollowedWrites(): bool
    {
        return $this->has_unfollowed_writes;
    }

    /**
     * The variables the loop writes whose value of the previous iteration is read, or is what the loop may be left
     * with: when the last pass changes one, what it goes into or what is checked with it isn't known yet
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    public function getFeedingVarIds(): array
    {
        $changing_var_ids = $this->written_var_ids + $this->defined_var_ids + $this->by_ref_arg_var_ids;
        $feeding_var_ids = array_intersect_key($this->feeding_var_ids, $changing_var_ids);

        return $this->overwritten_var_ids_at_first_exit === null
            ? $feeding_var_ids
            : $feeding_var_ids + array_diff_key($changing_var_ids, $this->overwritten_var_ids_at_first_exit);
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
        if (self::isLeftByBreak($node)) {
            --$this->breakable_depth;
        }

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
    private function addWrittenVarId(string $var_id, bool $assigns_value = true): void
    {
        $this->written_var_ids[$var_id] = true;
        $this->addLoopWrittenVarId($var_id, $assigns_value);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addDefinedVarId(string $var_id): void
    {
        $this->defined_var_ids[$var_id] = true;
        $this->addLoopWrittenVarId($var_id, assigns_value: true);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addLoopWrittenVarId(string $var_id, bool $assigns_value): void
    {
        // a function declared in the loop has its own variables, but the objects are shared, and so is `$this` with a
        // closure; a method of a class declared in the loop has its own `$this`
        if ($this->function_like_depth === 0
            || ($this->own_this_depth === 0 && (str_contains($var_id, '->') || str_contains($var_id, '::')))
            || !str_starts_with($var_id, '$')
        ) {
            $this->loop_written_var_ids[$var_id] = true;

            if ($assigns_value) {
                $this->loop_value_written_var_ids[$var_id] = true;
            }
        }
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
