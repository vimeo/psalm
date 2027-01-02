<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_pop;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function preg_match_all;
use function str_contains;
use function str_starts_with;

use const ARRAY_FILTER_USE_KEY;

/**
 * Finds the variables an iteration of a loop may read before it assigns them: what the previous iteration left in the
 * other ones is never seen.
 *
 * The states are the variables assigned on every path to a point, and the writes that a path to it doesn't overwrite
 * (see getWriteKey()), null where it isn't reached.
 *
 * @internal
 */
final class LoopCarriedVars
{
    /**
     * Whether each variable is read otherwise than to add to it (`$a[] = 1`, `$a .= "b"`, `$a++`)
     *
     * @var array<string, bool>
     */
    public array $read = [];

    /**
     * The levels at which each variable is pushed to (1 for `$a[] = 1`, 2 for `$a[$k][] = 1`), where it is only added
     * to; none for `$a[$k] = 1` or `$a++`
     *
     * @var array<string, array<int, true>>
     */
    public array $pushed_levels = [];

    /**
     * The variables with an item written to (`$a[$k]['b'] = 1`)
     *
     * @var array<string, true>
     */
    public array $written_items = [];

    /**
     * The variables and properties each one is a copy of
     *
     * @var array<string, array<string, true>>
     */
    public array $copies = [];

    /**
     * What is written to each variable or property of one (`this->a`) and may be left to the next iteration, where it
     * is written: the value of an expression, `$a++` or `$a .= 'b'` itself, or null for another value.
     *
     * @var array<string, array<int, array{Expr, Expr|null}>>
     */
    public array $writes = [];

    /**
     * The variables and properties given to a call, which may take them by reference
     *
     * @var array<string, true>
     */
    public array $given = [];

    /**
     * The variables in a condition, which may narrow them
     *
     * @var array<string, true>
     */
    public array $tested = [];

    /**
     * The last int a condition lets each variable go on from, upwards (1) or downwards (-1): 9 for `$a < 10`; and
     * whether the condition has already added the step to it (`++$a < 10`)
     *
     * @var array<string, array<1|-1, array{int, bool}>>
     */
    public array $limits = [];

    /**
     * The conditions around the current statement or expression, and of those before it that end with a jump, with what
     * they are for it to be reached
     *
     * @var list<array{Expr, bool}>
     */
    private array $conditions = [];

    /**
     * Those of each write (see getWriteKey())
     *
     * @var array<string, list<array{Expr, bool}>>
     */
    private array $write_conditions = [];

    /**
     * The variables every break, and every jump out of a statement around the loop (`break 2`), leaves with what its
     * own iteration assigned, null without one
     *
     * @var array<string, true>|null
     */
    public ?array $assigned_at_exits = null;

    private bool $reads_any = false;

    private bool $has_continue = false;

    /**
     * Whether the condition of the do-while itself is read: the next iteration starts with what it compares
     */
    private bool $is_at_end_of_do = false;

    /**
     * The writes the next iteration may start with (see getWriteKey())
     *
     * @var array<string, true>
     */
    private array $left_writes = [];

    /**
     * Whether the state after the current expression is not followed: what it writes may be left to the next iteration
     */
    private bool $leaves_writes = false;

    /**
     * The states where each loop or switch around the current statement is left
     *
     * @var list<list<array<string, true>>>
     */
    private array $breaks = [];

    /**
     * @param list<Expr> $conditions
     * @param list<Stmt> $stmts
     * @param array<Expr> $post_expressions
     * @param bool $reads_at_breaks whether a break leaves the loop with what the previous iteration left in a variable
     * @return self|null null when any variable may be read: through its name, a reference...
     */
    public static function collect(
        array $conditions,
        array $stmts,
        array $post_expressions,
        bool $is_do,
        bool $reads_at_breaks,
    ): ?self {
        $self = new self();
        $state = [];

        foreach ($is_do ? [] : $conditions as $condition) {
            [$state] = $self->condition($condition, $state);
        }

        $self->breaks[] = [];
        $at_end = $self->stmts($stmts, $state);
        $self->left_writes += $at_end ?? [];
        $self->assigned_at_exits = self::merge([
            $self->assigned_at_exits,
            ...($reads_at_breaks ? $self->breaks[0] ?? [] : []),
        ]);
        $self->breaks = [];
        $self->leaves_writes = true;

        // a `continue` gets there without what the rest of the body assigns
        $state = $self->has_continue ? $state : $at_end ?? $state;

        $self->is_at_end_of_do = $is_do;

        foreach ($is_do ? $conditions : [] as $condition) {
            $self->condition($condition, $state);
        }

        foreach ($post_expressions as $expr) {
            $self->statement($expr, $state);
        }

        foreach ($self->writes as $name => $writes) {
            $writes = array_filter(
                $writes,
                static fn(int $index): bool => isset($self->left_writes[self::getWriteKey($name, $index)]),
                ARRAY_FILTER_USE_KEY,
            );

            if ($writes === []) {
                unset($self->writes[$name]);
            } else {
                $self->writes[$name] = $writes;
            }

            // what an iteration adds to an int another operation may take back (`$a -= 3; if ($b) { $a = 5; }`,
            // `$a &= 7; $a++`)
            if (($self->read[$name] ?? null) === false && self::hasSeveralOperations($writes)) {
                $self->read[$name] = true;
            }
        }

        return $self->reads_any ? null : $self;
    }

    /**
     * Whether a variable is an operand of what is written to it (`$a .= 'b'`, `$a++`)
     *
     * @psalm-mutation-free
     */
    public function isOperandOfItsWrites(string $name): bool
    {
        foreach ($this->writes[$name] ?? [] as [$target, $value]) {
            if ($target instanceof Expr\Variable
                && ($value instanceof Expr\AssignOp || $value instanceof Expr\PreInc || $value instanceof Expr\PreDec
                    || $value instanceof Expr\PostInc || $value instanceof Expr\PostDec)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The variables and properties holding flags the loop sets or clears (`$a['b'] |= 1`, `$a = $a | 1`)
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public function getFlagVarIds(): array
    {
        $var_ids = [];

        foreach ($this->writes as $name => $writes) {
            foreach ($writes as [, $value]) {
                if ($value instanceof Expr\AssignOp\BitwiseAnd || $value instanceof Expr\BinaryOp\BitwiseAnd
                    || $value instanceof Expr\AssignOp\BitwiseOr || $value instanceof Expr\BinaryOp\BitwiseOr
                    || $value instanceof Expr\AssignOp\BitwiseXor || $value instanceof Expr\BinaryOp\BitwiseXor
                ) {
                    $var_ids['$' . $name] = true;
                }
            }
        }

        return $var_ids;
    }

    /**
     * The variables and properties no calculation is assigned to, nor a copy of another one (`$a = min($a, $b)`):
     * their ints hardly grow with each iteration
     *
     * @return array<string, true>
     */
    public function getUncalculatedVarIds(): array
    {
        $var_ids = [];

        foreach ($this->writes as $name => $writes) {
            if (array_all($writes, static fn(array $write): bool => !self::mayGrow($write[1]))) {
                $var_ids['$' . $name] = true;
            }
        }

        return $var_ids;
    }

    private static function mayGrow(?Expr $value): bool
    {
        if ($value === null || $value instanceof Expr\Variable || $value instanceof Expr\PropertyFetch) {
            return true;
        }

        if ($value instanceof Expr\CallLike
            && !($value instanceof Expr\FuncCall && $value->name instanceof Node\Name
                && in_array($value->name->toLowerString(), ['min', 'max'], true))
        ) {
            return false;
        }

        return (new NodeFinder())->findFirst(
            [$value],
            static fn(Node $node): bool => $node instanceof Expr\AssignOp
                || $node instanceof Expr\PreInc || $node instanceof Expr\PreDec
                || $node instanceof Expr\PostInc || $node instanceof Expr\PostDec
                || ($node instanceof Expr\BinaryOp
                    && in_array($node->getOperatorSigil(), ['+', '-', '*', '**', '/', '%', '<<', '>>'], true)),
        ) !== null;
    }

    /**
     * @param array<int, array{Expr, Expr|null}> $writes
     * @psalm-pure
     */
    private static function hasSeveralOperations(array $writes): bool
    {
        $operations = [];

        foreach ($writes as [$target, $value]) {
            if (!$value instanceof Expr\AssignOp\Concat) {
                $operations[match (true) {
                    $value instanceof Expr\AssignOp\BitwiseAnd => '&',
                    $value instanceof Expr\AssignOp\BitwiseOr => '|',
                    $value instanceof Expr\AssignOp,
                    $value instanceof Expr\PreInc, $value instanceof Expr\PreDec,
                    $value instanceof Expr\PostInc, $value instanceof Expr\PostDec => '+',
                    $target instanceof Expr\Variable => '=',
                    default => '',
                }] = true;
            }
        }

        unset($operations['']);

        return count($operations) > 1;
    }

    /**
     * @param array<Stmt> $stmts
     * @param array<string, true>|null $state
     * @return array<string, true>|null
     */
    private function stmts(array $stmts, ?array $state): ?array
    {
        $conditions = $this->conditions;

        foreach ($stmts as $stmt) {
            // what follows a jump isn't reached
            if ($state === null) {
                break;
            }

            $comment = $stmt->getDocComment()?->getText() ?? '';

            if (str_contains($comment, '@psalm-trace') || str_contains($comment, '@psalm-check-type')) {
                preg_match_all('/\$(\w+)/', $comment, $matches);

                foreach ($matches[1] ?? [] as $name) {
                    if (!isset($state[$name])) {
                        $this->read[$name] = true;
                    }
                }
            }

            $state = $this->stmt($stmt, $state);
        }

        $this->conditions = $conditions;

        return $state;
    }

    /**
     * @param array<string, true> $state
     * @return array<string, true>|null
     */
    private function stmt(Stmt $stmt, array $state): ?array
    {
        if ($stmt instanceof Stmt\Expression) {
            $state = $this->statement($stmt->expr, $state);

            return $stmt->expr instanceof Expr\Throw_ || $stmt->expr instanceof Expr\Exit_ ? null : $state;
        }

        if ($stmt instanceof Stmt\Block) {
            return $this->stmts($stmt->stmts, $state);
        }

        if ($stmt instanceof Stmt\If_) {
            [$if_true, $if_false] = $this->condition($stmt->cond, $state);
            $conditions = $this->conditions;
            $this->conditions = [...$conditions, [$stmt->cond, true]];
            $ends = [$this->stmts($stmt->stmts, $if_true)];
            $this->conditions = [...$conditions, [$stmt->cond, false]];

            foreach ($stmt->elseifs as $elseif) {
                [$if_true, $if_false] = $this->condition($elseif->cond, $if_false);
                $at_else = $this->conditions;
                $this->conditions[] = [$elseif->cond, true];
                $ends[] = $this->stmts($elseif->stmts, $if_true);
                $this->conditions = [...$at_else, [$elseif->cond, false]];
            }

            $ends[] = $this->stmts($stmt->else->stmts ?? [], $if_false);
            $this->conditions = $conditions;

            if ($ends[0] === null) {
                $this->conditions[] = [$stmt->cond, false];
                $this->addLimitsOnceFalse($stmt->cond);
            }

            return self::merge($ends);
        }

        if ($stmt instanceof Stmt\Foreach_) {
            return $this->foreachStmt($stmt, $state);
        }

        if ($stmt instanceof Stmt\While_) {
            [$if_true, $if_false] = $this->condition($stmt->cond, $state);
            [$at_end, $breaks] = $this->loopBody($stmt->stmts, $if_true);

            return self::merge([self::addWritesOf($if_false, [$at_end]), ...$breaks]);
        }

        if ($stmt instanceof Stmt\Do_) {
            [$at_end, $breaks] = $this->loopBody($stmt->stmts, $state);
            [, $if_false] = $this->condition(
                $stmt->cond,
                self::addWritesOf($breaks !== [] ? $state : $at_end ?? $state, [$at_end, ...$breaks]),
            );

            return self::merge([$if_false, ...$breaks]);
        }

        if ($stmt instanceof Stmt\For_) {
            foreach ($stmt->init as $expr) {
                $state = $this->expr($expr, $state);
            }

            $if_true = $if_false = $state;

            foreach ($stmt->cond as $condition) {
                [$if_true, $if_false] = $this->condition($condition, $if_true);
            }

            [$at_end, $breaks] = $this->loopBody($stmt->stmts, $if_true);
            $at_end = $breaks !== [] ? self::addWritesOf($if_true, [$at_end, ...$breaks]) : $at_end;

            if ($at_end !== null) {
                foreach ($stmt->loop as $expr) {
                    $at_end = $this->statement($expr, $at_end);
                }
            }

            return self::merge([self::addWritesOf($if_false, [$at_end]), ...$breaks]);
        }

        if ($stmt instanceof Stmt\Switch_) {
            return $this->switchStmt($stmt, $state);
        }

        if ($stmt instanceof Stmt\TryCatch) {
            // an exception leaves what the body wrote before it
            $leaves_writes = $this->leaves_writes;
            $this->leaves_writes = true;
            $ends = [$this->stmts($stmt->stmts, $state)];
            $this->leaves_writes = $leaves_writes;

            foreach ($stmt->catches as $catch) {
                $ends[] = $this->stmts(
                    $catch->stmts,
                    $catch->var !== null ? $this->assign($catch->var, $state) : $state,
                );
            }

            $end = self::merge($ends);

            if ($stmt->finally !== null) {
                // it runs with what the try had assigned so far, and what it leaves after an exception is only found by
                // the next pass
                $this->reads_any = true;
            }

            return $end;
        }

        if ($stmt instanceof Stmt\Break_ || $stmt instanceof Stmt\Continue_) {
            $levels = $stmt->num instanceof Node\Scalar\Int_ ? $stmt->num->value : 1;
            $target = count($this->breaks) - $levels;

            if (isset($this->breaks[$target])) {
                $this->breaks[$target][] = $state;

                if ($target === 0 && $stmt instanceof Stmt\Continue_) {
                    $this->left_writes += $state;
                    $this->has_continue = true;
                }
            } else {
                $this->assigned_at_exits = self::merge([$this->assigned_at_exits, $state]);
            }

            return null;
        }

        if ($stmt instanceof Stmt\Return_) {
            if ($stmt->expr !== null) {
                $this->expr($stmt->expr, $state);
            }

            return null;
        }

        if ($stmt instanceof Stmt\Echo_) {
            foreach ($stmt->exprs as $expr) {
                $state = $this->expr($expr, $state);
            }

            return $state;
        }

        if ($stmt instanceof Stmt\Unset_) {
            foreach ($stmt->vars as $var) {
                if ($var instanceof Expr\Variable && is_string($var->name)) {
                    // gone where the next iteration starts too, but this one may be the first to define it
                    $state = $this->expr($var, $state);
                    $state[$var->name] = true;
                } else {
                    $state = $this->expr($var, $state);
                }
            }

            return $state;
        }

        if ($stmt instanceof Stmt\Nop || $stmt instanceof Stmt\InlineHTML) {
            return $state;
        }

        // static, global, goto, declare...
        $this->reads_any = true;

        return $state;
    }

    /**
     * @param array<Stmt> $stmts
     * @param array<string, true> $state
     * @return array{array<string, true>|null, list<array<string, true>>} what the end of the body and the jumps out of
     *                                                                   it, continues included, have assigned
     */
    private function loopBody(array $stmts, array $state): array
    {
        $this->breaks[] = [];
        $at_end = $this->stmts($stmts, $state);

        return [$at_end, array_pop($this->breaks) ?? []];
    }

    /**
     * @param array<string, true> $state
     * @return array<string, true>|null
     */
    private function foreachStmt(Stmt\Foreach_ $stmt, array $state): ?array
    {
        $state = $this->expr($stmt->expr, $state);
        $in_body = $state;

        foreach ([$stmt->keyVar, $stmt->valueVar] as $target) {
            $in_body = $target !== null ? $this->assign($target, $in_body) : $in_body;
        }

        if ($stmt->byRef) {
            $this->readAll($stmt->expr);
            $this->readAll($stmt->valueVar);
        }

        [$at_end, $breaks] = $this->loopBody($stmt->stmts, $in_body);

        // the body runs at least once
        if ($breaks === [] && $stmt->expr instanceof Expr\Array_
            && array_any($stmt->expr->items, static fn(Node\ArrayItem $item): bool => !$item->unpack)
        ) {
            return $at_end;
        }

        return self::addWritesOf($state, [$in_body, $at_end, ...$breaks]);
    }

    /**
     * @param array<string, true> $state
     * @return array<string, true>|null
     */
    private function switchStmt(Stmt\Switch_ $stmt, array $state): ?array
    {
        $this->addTested($stmt->cond);
        $state = $this->expr($stmt->cond, $state);
        $this->breaks[] = [];
        $previous_end = null;
        $has_default = false;

        foreach ($stmt->cases as $case) {
            if ($case->cond !== null) {
                $this->exprAside($case->cond, $state);
            } else {
                $has_default = true;
            }

            $previous_end = $this->stmts(
                $case->stmts,
                self::merge([$state, $previous_end]),
            );
        }

        $ends = [$previous_end, ...array_pop($this->breaks) ?? []];

        return self::merge($has_default ? $ends : [$state, ...$ends]);
    }

    /**
     * @param array<string, true> $state
     * @return array{array<string, true>, array<string, true>} once the condition is true, and once it is false
     */
    private function condition(Expr $expr, array $state): array
    {
        if ($expr instanceof Expr\BooleanNot) {
            [$if_true, $if_false] = $this->condition($expr->expr, $state);
            $this->addLimit($expr->expr, false);

            return [$if_false, $if_true];
        }

        if ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd) {
            [$left_true, $left_false] = $this->condition($expr->left, $state);
            $conditions = $this->conditions;
            $this->conditions[] = [$expr->left, true];
            [$if_true, $right_false] = $this->condition($expr->right, $left_true);
            $this->conditions = $conditions;

            return [$if_true, self::mergeTwo($left_false, $right_false)];
        }

        if ($expr instanceof Expr\BinaryOp\BooleanOr || $expr instanceof Expr\BinaryOp\LogicalOr) {
            [$left_true, $left_false] = $this->condition($expr->left, $state);
            $conditions = $this->conditions;
            $this->conditions[] = [$expr->left, false];
            [$right_true, $if_false] = $this->condition($expr->right, $left_false);
            $this->conditions = $conditions;

            return [self::mergeTwo($left_true, $right_true), $if_false];
        }

        $this->addTested($expr);
        $this->addLimit($expr);
        $state = $this->expr($expr, $state);

        return [$state, $state];
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addLimit(Expr $expr, bool $is_true = true, bool $is_after_writes = false): void
    {
        [$lower, $higher, $is_strict] = match (true) {
            $expr instanceof Expr\BinaryOp\Smaller => [$expr->left, $expr->right, true],
            $expr instanceof Expr\BinaryOp\SmallerOrEqual => [$expr->left, $expr->right, false],
            $expr instanceof Expr\BinaryOp\Greater => [$expr->right, $expr->left, true],
            $expr instanceof Expr\BinaryOp\GreaterOrEqual => [$expr->right, $expr->left, false],
            default => [null, null, false],
        };

        if ($lower === null || $higher === null) {
            return;
        }

        if (!$is_true) {
            [$lower, $higher, $is_strict] = [$higher, $lower, !$is_strict];
        }

        foreach ([1 => [$lower, $higher], -1 => [$higher, $lower]] as $direction => [$counter, $limit]) {
            $limit = self::getInt($limit);
            // the value compared is the one the step gave
            $is_stepped = $counter instanceof Expr\PreInc || $counter instanceof Expr\PreDec
                || ($counter instanceof Expr\Variable && is_string($counter->name)
                    && ($this->is_at_end_of_do || ($is_after_writes && isset($this->writes[$counter->name]))));

            if ($counter instanceof Expr\PreInc || $counter instanceof Expr\PreDec
                || $counter instanceof Expr\PostInc || $counter instanceof Expr\PostDec
            ) {
                $counter = $counter->var;
            }

            if ($limit === null || !$counter instanceof Expr\Variable || !is_string($counter->name)) {
                continue;
            }

            $last = $is_strict ? $limit - $direction : $limit;
            $known = $this->limits[$counter->name][$direction] ?? null;

            if ($known === null || ($direction === 1 ? $last > $known[0] : $last < $known[0])) {
                $this->limits[$counter->name][$direction] = [$last, $is_stepped];
            }
        }
    }

    /**
     * The iteration goes on past an `if` ending with a jump (`if ($a >= 10) break;`) once its condition is false
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addLimitsOnceFalse(Expr $condition): void
    {
        if ($condition instanceof Expr\BinaryOp\BooleanOr) {
            $this->addLimitsOnceFalse($condition->left);
            $this->addLimitsOnceFalse($condition->right);
        } else {
            $this->addLimit($condition, false, true);
        }
    }

    /**
     * Whether conditions may keep every iteration from writing to a variable, for what it holds before the loop
     * (`$a = 0; while ($b) { if ($a > 0) $a++; }`)
     */
    public function mayNeverWrite(string $name, Union $type): bool
    {
        $start = match (true) {
            $type->isSingleIntLiteral() => $type->getSingleIntLiteral()->value,
            $type->isEmptyArray() => [],
            default => null,
        };

        return $start !== null && array_all(
            $this->writes[$name] ?? [],
            fn(array $_, int $index): bool => array_any(
                $this->write_conditions[self::getWriteKey($name, $index)] ?? [],
                static fn(array $condition): bool => self::contradicts($condition[0], $condition[1], $name, $start),
            ),
        );
    }

    /**
     * Whether a part of a condition that is to be true or false isn't, for a value of a variable
     *
     * @param int|array<never, never> $value
     */
    private static function contradicts(Expr $condition, bool $expected, string $name, int|array $value): bool
    {
        if ($condition instanceof Expr\BooleanNot) {
            return self::contradicts($condition->expr, !$expected, $name, $value);
        }

        if ($condition instanceof Expr\Variable) {
            return $condition->name === $name && (bool) $value !== $expected;
        }

        if (!$condition instanceof Expr\BinaryOp) {
            return false;
        }

        $sigil = $condition->getOperatorSigil();

        if (in_array($sigil, ['&&', '||', 'and', 'or'], true)) {
            return self::contradicts($condition->left, $expected, $name, $value)
                || self::contradicts($condition->right, $expected, $name, $value);
        }

        [$left, $right] = array_map(
            static fn(Expr $side): int|array|null => match (true) {
                $side instanceof Expr\Variable && $side->name === $name => $value,
                $side instanceof Expr\Array_ && $side->items === [] => [],
                default => self::getInt($side),
            },
            [$condition->left, $condition->right],
        );

        $is_true = $left === null || $right === null ? null : match ($sigil) {
            '===', '==' => $left === $right,
            '!==', '!=' => $left !== $right,
            '<' => $left < $right,
            '<=' => $left <= $right,
            '>' => $left > $right,
            '>=' => $left >= $right,
            default => null,
        };

        return $is_true !== null && $is_true !== $expected;
    }

    /**
     * @psalm-mutation-free
     */
    public static function getInt(Expr $expr): ?int
    {
        $value = $expr instanceof Expr\UnaryMinus ? $expr->expr : $expr;

        // far enough from the bounds of the ints to add to it
        return $value instanceof Node\Scalar\Int_ && $value->value < 1 << 30
            ? ($value === $expr ? $value->value : -$value->value)
            : null;
    }

    /**
     * @param array<string, true> $state
     * @return array<string, true>
     */
    private function expr(Expr $expr, array $state): array
    {
        if ($expr instanceof Expr\Variable) {
            if (is_string($expr->name)) {
                if (!isset($state[$expr->name])) {
                    $this->read[$expr->name] = true;
                }
            } else {
                $this->reads_any = true;
            }

            return $state;
        }

        if ($expr instanceof Expr\Assign) {
            $name = self::getName($expr->var);

            if ($name !== null) {
                $this->addCopies($name, $expr->expr);
            }

            return $this->assign($expr->var, $this->expr($expr->expr, $state), [], $expr->expr);
        }

        if ($expr instanceof Expr\AssignRef) {
            $state = $this->expr($expr->expr, $state);
            $this->readAll($expr->var);
            $this->readAll($expr->expr);

            return $state;
        }

        if ($expr instanceof Expr\PreInc || $expr instanceof Expr\PreDec
            || $expr instanceof Expr\PostInc || $expr instanceof Expr\PostDec
        ) {
            return $this->expr($expr->var, $this->addWrite($expr->var, $expr, $state));
        }

        if ($expr instanceof Expr\AssignOp\Coalesce) {
            $this->addTested($expr->var);
            $state = $this->expr($expr->var, $state);
            $this->exprAside($expr->expr, $state);

            return $this->addWrite($expr->var, $expr, $state);
        }

        if ($expr instanceof Expr\AssignOp) {
            $state = $this->addWrite($expr->var, $expr, $this->expr($expr->expr, $state));

            return $this->expr($expr->var, $state);
        }

        if ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd
            || $expr instanceof Expr\BinaryOp\BooleanOr || $expr instanceof Expr\BinaryOp\LogicalOr
        ) {
            [$if_true, $if_false] = $this->condition($expr, $state);

            return self::mergeTwo($if_true, $if_false);
        }

        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            $state = $this->expr($expr->left, $state);
            $this->exprAside($expr->right, $state);

            return $state;
        }

        if ($expr instanceof Expr\Ternary) {
            [$if_true, $if_false] = $this->condition($expr->cond, $state);
            $conditions = $this->conditions;
            $this->conditions[] = [$expr->cond, true];
            $if_true = $expr->if !== null ? $this->expr($expr->if, $if_true) : $if_true;
            $this->conditions = [...$conditions, [$expr->cond, false]];
            $if_false = $this->expr($expr->else, $if_false);
            $this->conditions = $conditions;

            return self::mergeTwo($if_true, $if_false);
        }

        if ($expr instanceof Expr\Match_) {
            $this->addTested($expr->cond);
            $state = $this->expr($expr->cond, $state);

            foreach ($expr->arms as $arm) {
                $in_arm = $state;

                foreach ($arm->conds ?? [] as $i => $condition) {
                    $at_condition = $this->exprAside($condition, $state);
                    $in_arm = $i === 0 ? $at_condition : $state;
                }

                $this->exprAside($arm->body, $in_arm);
            }

            return $state;
        }

        if ($expr instanceof Expr\Closure) {
            foreach ($expr->uses as $use) {
                $this->expr($use->var, $state);

                if ($use->byRef) {
                    $this->readAll($use->var);
                }
            }

            return $state;
        }

        if ($expr instanceof Expr\ArrowFunction) {
            $this->exprAside($expr->expr, $state);

            return $state;
        }

        if ($expr instanceof Expr\Include_ || $expr instanceof Expr\Eval_
            || ($expr instanceof Expr\FuncCall
                && $expr->name instanceof Node\Name
                && in_array(
                    $expr->name->toLowerString(),
                    ['compact', 'extract', 'get_defined_vars', 'parse_str'],
                    true,
                ))
        ) {
            $this->reads_any = true;

            return $state;
        }

        if ($expr instanceof Expr\FuncCall
            && $expr->name instanceof Node\Name
            && in_array($expr->name->toLowerString(), ['preg_match', 'preg_match_all'], true)
            && !$expr->isFirstClassCallable()
        ) {
            foreach ($expr->getArgs() as $i => $arg) {
                // the matches are only written
                $state = $i === 2 && $arg->name === null
                    ? $this->assign($arg->value, $state)
                    : $this->expr($arg->value, $state);
            }

            return $state;
        }

        if ($expr instanceof Expr\FuncCall
            && $expr->name instanceof Node\Name
            && $expr->name->toLowerString() === 'assert'
        ) {
            $this->addTested($expr);
        }

        if ($expr instanceof Expr\NullsafeMethodCall || $expr instanceof Expr\NullsafePropertyFetch) {
            $state = $this->expr($expr->var, $state);
            $this->children($expr, $state);

            return $state;
        }

        return $this->children($expr, $state);
    }

    /**
     * Whether what an operation makes of a variable once tells which way the next ones move it: `$a *= -2` doesn't
     *
     * @psalm-mutation-free
     */
    private static function goesOnTheSameWay(Expr\AssignOp $expr): bool
    {
        return match (true) {
            $expr instanceof Expr\AssignOp\Plus,
            $expr instanceof Expr\AssignOp\Minus,
            $expr instanceof Expr\AssignOp\Concat => true,
            $expr instanceof Expr\AssignOp\Mul => (self::getInt($expr->expr) ?? 0) > 0,
            $expr instanceof Expr\AssignOp\BitwiseOr,
            $expr instanceof Expr\AssignOp\BitwiseAnd => (self::getInt($expr->expr) ?? -1) >= 0
                || $expr->expr instanceof Expr\ConstFetch || $expr->expr instanceof Expr\ClassConstFetch,
            default => false,
        };
    }

    /**
     * @param array<string, true> $state
     * @return array<string, true>
     */
    private function statement(Expr $expr, array $state): array
    {
        if (($expr instanceof Expr\AssignOp && self::goesOnTheSameWay($expr))
            || $expr instanceof Expr\PreInc || $expr instanceof Expr\PreDec
            || $expr instanceof Expr\PostInc || $expr instanceof Expr\PostDec
        ) {
            if ($expr->var instanceof Expr\Variable) {
                $state = $expr instanceof Expr\AssignOp ? $this->expr($expr->expr, $state) : $state;

                return $this->addTo($expr->var, $this->addWrite($expr->var, $expr, $state), []);
            }
        }

        return $this->expr($expr, $state);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addCopies(string $to, Expr $expr): void
    {
        $name = self::getName($expr);

        if ($name !== null) {
            $this->copies[$to][$name] = true;
        } elseif ($expr instanceof Expr\Ternary) {
            $this->addCopies($to, $expr->if ?? $expr->cond);
            $this->addCopies($to, $expr->else);
        } elseif ($expr instanceof Expr\BinaryOp\Coalesce) {
            $this->addCopies($to, $expr->left);
            $this->addCopies($to, $expr->right);
        } elseif ($expr instanceof Expr\Assign) {
            $this->addCopies($to, $expr->expr);
        }
    }

    /**
     * @param array<string, true> $state
     * @return array<string, true>
     */
    private function children(Node $node, array $state): array
    {
        foreach ($node->getSubNodeNames() as $name) {
            /** @var array<Node|scalar|null>|Node|scalar|null $child */
            $child = $node->$name;

            foreach (is_array($child) ? $child : [$child] as $item) {
                if ($item instanceof Node\Arg) {
                    $this->addGiven($item->value);
                }

                if ($item instanceof Expr) {
                    $state = $this->expr($item, $state);
                } elseif ($item instanceof Stmt\Class_) {
                    /** @var array<Node\Arg> $args */
                    $args = $item->getAttribute('args', []);

                    foreach ($args as $arg) {
                        $this->addGiven($arg->value);
                        $state = $this->expr($arg->value, $state);
                    }
                } elseif ($item instanceof Node && !$item instanceof Stmt) {
                    $state = $this->children($item, $state);
                }
            }
        }

        return $state;
    }

    /**
     * @param array<string, true> $state
     * @param list<Expr|null> $offsets those of the target assigned to
     * @return array<string, true>
     */
    private function assign(Expr $target, array $state, array $offsets = [], ?Expr $value = null): array
    {
        if ($target instanceof Expr\Variable && is_string($target->name)) {
            foreach ($this->writes[$target->name] ?? [] as $index => $_) {
                unset($state[self::getWriteKey($target->name, $index)]);
            }

            $state = $this->addWrite($target, $value, $state);
            $state[$target->name] = true;

            return $state;
        }

        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item === null) {
                    continue;
                }

                if ($item->byRef) {
                    $this->readAll($item->value);
                }

                $state = $item->key !== null ? $this->expr($item->key, $state) : $state;
                $state = $this->assign($item->value, $state);
            }

            return $state;
        }

        if ($target instanceof Expr\ArrayDimFetch) {
            $state = $this->addWrite($target, $offsets === [] ? $value : null, $state);
            $state = $target->dim !== null ? $this->expr($target->dim, $state) : $state;

            return $this->addTo($target->var, $state, [$target->dim, ...$offsets]);
        }

        return $this->expr($target, $this->addWrite($target, $value, $state));
    }

    /**
     * @param array<string, true> $state
     * @return array<string, true>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addWrite(Expr $target, ?Expr $value, array $state): array
    {
        $written = $target;

        while ($written instanceof Expr\ArrayDimFetch) {
            $written = $written->var;
        }

        $name = self::getName($written);

        if ($name !== null) {
            $key = self::getWriteKey($name, count($this->writes[$name] ?? []));
            $this->writes[$name][] = [$target, $value];
            $this->write_conditions[$key] = $this->conditions;
            $state[$key] = true;

            if ($this->leaves_writes) {
                $this->left_writes[$key] = true;
            }

            return $state;
        }

        return $written instanceof Expr\PropertyFetch ? $this->addWrite($written->var, null, $state) : $state;
    }

    private function addTested(Expr $expr): void
    {
        foreach ((new NodeFinder)->findInstanceOf([$expr], Expr\Variable::class) as $variable) {
            if (is_string($variable->name)) {
                $this->tested[$variable->name] = true;
            }
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addGiven(Expr $expr): void
    {
        while ($expr instanceof Expr\ArrayDimFetch || $expr instanceof Expr\PropertyFetch) {
            if (($name = self::getName($expr)) !== null) {
                $this->given[$name] = true;
            }

            $expr = $expr->var;
        }

        if (($name = self::getName($expr)) !== null) {
            $this->given[$name] = true;
        }
    }

    /**
     * @return string|null `a` for `$a`, `a->b` for `$a->b`
     * @psalm-mutation-free
     */
    private static function getName(Expr $expr): ?string
    {
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $expr->name;
        }

        return $expr instanceof Expr\PropertyFetch
            && $expr->var instanceof Expr\Variable && is_string($expr->var->name)
            && $expr->name instanceof Node\Identifier
            ? $expr->var->name . '->' . $expr->name->name
            : null;
    }

    /**
     * @param array<string, true> $state
     * @param list<Expr|null> $offsets those of the target assigned to
     * @return array<string, true>
     */
    private function addTo(Expr $target, array $state, array $offsets): array
    {
        if ($target instanceof Expr\Variable && is_string($target->name)) {
            if (!isset($state[$target->name])) {
                $this->read[$target->name] ??= false;
                $this->pushed_levels[$target->name] ??= [];

                if (count($offsets) > 1) {
                    $this->written_items[$target->name] = true;
                }

                foreach ($offsets as $level => $offset) {
                    if ($offset === null) {
                        $this->pushed_levels[$target->name][$level + 1] = true;
                    }
                }
            }

            return $state;
        }

        return $target instanceof Expr\ArrayDimFetch
            ? $this->assign($target, $state, $offsets)
            : $this->expr($target, $state);
    }

    private function readAll(Expr $expr): void
    {
        $this->expr($expr, []);

        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            $this->read[$expr->name] = true;
        }
    }

    /**
     * The state after the expression, which isn't the one the code after it starts with
     *
     * @param array<string, true> $state
     * @return array<string, true>
     */
    private function exprAside(Expr $expr, array $state): array
    {
        $leaves_writes = $this->leaves_writes;
        $this->leaves_writes = true;
        $state = $this->expr($expr, $state);
        $this->leaves_writes = $leaves_writes;

        return $state;
    }

    /**
     * The key in the states of a write to a variable or property: no variable has such a name
     *
     * @psalm-pure
     */
    private static function getWriteKey(string $name, int $index): string
    {
        return '#' . $name . '#' . $index;
    }

    /**
     * @param array<string, true> $state
     * @param list<array<string, true>|null> $others
     * @return array<string, true> the state, which may also be reached with the writes of the other ones
     * @psalm-pure
     */
    private static function addWritesOf(array $state, array $others): array
    {
        foreach ($others as $other) {
            foreach ($other ?? [] as $key => $_) {
                if (str_starts_with($key, '#')) {
                    $state[$key] = true;
                }
            }
        }

        return $state;
    }

    /**
     * @param array<string, true> $state
     * @param array<string, true> $other
     * @return array<string, true>
     * @psalm-pure
     */
    private static function mergeTwo(array $state, array $other): array
    {
        return self::addWritesOf(array_intersect_key($state, $other), [$state, $other]);
    }

    /**
     * @param list<array<string, true>|null> $states
     * @return array<string, true>|null
     * @psalm-pure
     */
    private static function merge(array $states): ?array
    {
        $merged = null;

        foreach ($states as $state) {
            if ($state !== null) {
                $merged = $merged === null ? $state : self::mergeTwo($merged, $state);
            }
        }

        return $merged;
    }
}
