<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\NodeFinder;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\NodeTypeProvider;

use function array_key_last;
use function array_keys;
use function count;
use function in_array;
use function reset;

/**
 * @internal
 */
final class ScopeAnalyzer
{
    public const ACTION_END = 'END';
    public const ACTION_BREAK = 'BREAK';
    public const ACTION_CONTINUE = 'CONTINUE';
    public const ACTION_LEAVE_SWITCH = 'LEAVE_SWITCH';
    public const ACTION_LEAVE_LOOP = 'LEAVE_LOOP';
    public const ACTION_NONE = 'NONE';
    public const ACTION_RETURN = 'RETURN';

    /**
     * Whether a goto is somewhere in the statements: it is no control action, but it leaves the code around it, so
     * what follows a loop that has one is not known to be unreachable
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     */
    public static function containsGoto(array $stmts): bool
    {
        return (new NodeFinder())->findFirstInstanceOf($stmts, PhpParser\Node\Stmt\Goto_::class) !== null;
    }

    /**
     * Whether no path through statements with these control actions reaches the code after them
     *
     * @param array<string> $control_actions
     * @psalm-pure
     */
    public static function leavesScope(array $control_actions): bool
    {
        return $control_actions && !in_array(self::ACTION_NONE, $control_actions, true);
    }

    /**
     * @param array<PhpParser\Node> $stmts
     * @param list<'loop'|'switch'|'outer_switch'> $break_types the loops and switches around the statements that are
     *                                                         not left to the caller as ACTION_BREAK and
     *                                                         ACTION_CONTINUE, the outermost one first; an outer
     *                                                         switch is one around the switch whose case actions
     *                                                         these are
     * @param bool $return_is_exit Exit and Throw statements are treated differently from return if this is false
     * @param bool $skip_impossible_else treat the missing else of an if whose conditions matched every value
     *                                   (see NodeDataProvider::isImplicitElseImpossible()) as leaving
     * @return list<string> the ACTION_* constants
     */
    public static function getControlActions(
        array $stmts,
        ?NodeDataProvider $nodes,
        array $break_types,
        bool $return_is_exit = true,
        bool $skip_impossible_else = false,
    ): array {
        $actions = self::getActions($stmts, $nodes, count($break_types), $skip_impossible_else);

        if ($return_is_exit && isset($actions[self::ACTION_RETURN])) {
            unset($actions[self::ACTION_RETURN]);
            $actions[self::ACTION_END] = true;
        }

        foreach ($break_types as $index => $break_type) {
            $break = self::ACTION_BREAK . ':' . $index;
            $continue = self::ACTION_CONTINUE . ':' . $index;

            // a `continue` of a switch leaves it like a `break`
            if (isset($actions[$break]) || (isset($actions[$continue]) && $break_type !== 'loop')) {
                $actions[match ($break_type) {
                    'loop' => self::ACTION_LEAVE_LOOP,
                    'switch' => self::ACTION_LEAVE_SWITCH,
                    'outer_switch' => self::ACTION_BREAK,
                }] = true;
            }

            unset($actions[$break], $actions[$continue]);
        }

        return array_keys($actions);
    }

    /**
     * The ways out of the statements, with ACTION_NONE if their end is reached. A `break` or `continue` of one of the
     * $depth loops and switches around them is `BREAK:n` or `CONTINUE:n`, 0 being the outermost one.
     *
     * @param array<PhpParser\Node> $stmts
     * @return non-empty-array<string, true>
     */
    private static function getActions(
        array $stmts,
        ?NodeDataProvider $nodes,
        int $depth,
        bool $skip_impossible_else,
    ): array {
        $actions = [];

        foreach ($stmts as $stmt) {
            $stmt_actions = match (true) {
                $stmt instanceof PhpParser\Node\Stmt\Expression => self::getExpressionActions($stmt, $nodes),
                $stmt instanceof PhpParser\Node\Stmt\Return_ => self::getReturnActions($stmt, $nodes),
                $stmt instanceof PhpParser\Node\Stmt\If_
                    => self::getIfActions($stmt, $nodes, $depth, $skip_impossible_else),
                $stmt instanceof PhpParser\Node\Stmt\Foreach_,
                $stmt instanceof PhpParser\Node\Stmt\For_,
                $stmt instanceof PhpParser\Node\Stmt\While_,
                $stmt instanceof PhpParser\Node\Stmt\Do_
                    => self::getLoopActions($stmt, $nodes, $depth, $skip_impossible_else),
                $stmt instanceof PhpParser\Node\Stmt\Break_,
                $stmt instanceof PhpParser\Node\Stmt\Continue_ => self::getJumpActions($stmt, $depth),
                $stmt instanceof PhpParser\Node\Stmt\TryCatch
                    => self::getTryActions($stmt, $nodes, $depth, $skip_impossible_else),
                $stmt instanceof PhpParser\Node\Stmt\Switch_
                    => self::getSwitchActions($stmt, $nodes, $depth, $skip_impossible_else),
                $stmt instanceof PhpParser\Node\Stmt\Block
                    => self::getActions($stmt->stmts, $nodes, $depth, $skip_impossible_else),
                default => [self::ACTION_NONE => true],
            };

            if (!isset($stmt_actions[self::ACTION_NONE])) {
                return $actions + $stmt_actions;
            }

            unset($stmt_actions[self::ACTION_NONE]);
            $actions += $stmt_actions;
        }

        $actions[self::ACTION_NONE] = true;

        return $actions;
    }

    /**
     * @return non-empty-array<string, true>
     */
    private static function getExpressionActions(
        PhpParser\Node\Stmt\Expression $stmt,
        ?NodeDataProvider $nodes,
    ): array {
        // a call of a function that always exits is an exit itself
        $exits = $stmt->expr instanceof PhpParser\Node\Expr\Exit_
            || $stmt->expr instanceof PhpParser\Node\Expr\Throw_
            || $nodes?->getType($stmt->expr)?->isNever();

        return [$exits ? self::ACTION_END : self::ACTION_NONE => true];
    }

    /**
     * @return non-empty-array<string, true>
     */
    private static function getReturnActions(PhpParser\Node\Stmt\Return_ $stmt, ?NodeDataProvider $nodes): array
    {
        // don't consider a return if the expression never returns (e.g. a throw inside a short closure)
        $exits = $stmt->expr && $nodes?->getType($stmt->expr)?->isNever();

        return [$exits ? self::ACTION_END : self::ACTION_RETURN => true];
    }

    /**
     * @return non-empty-array<string, true>
     */
    private static function getJumpActions(
        PhpParser\Node\Stmt\Break_|PhpParser\Node\Stmt\Continue_ $stmt,
        int $depth,
    ): array {
        $action = $stmt instanceof PhpParser\Node\Stmt\Break_ ? self::ACTION_BREAK : self::ACTION_CONTINUE;

        $target = match (true) {
            $stmt->num === null => $depth - 1,
            $stmt->num instanceof PhpParser\Node\Scalar\Int_ => $depth - $stmt->num->value,
            default => -1,
        };

        return [$target >= 0 ? $action . ':' . $target : $action => true];
    }

    /**
     * @return non-empty-array<string, true>
     */
    private static function getIfActions(
        PhpParser\Node\Stmt\If_ $stmt,
        ?NodeDataProvider $nodes,
        int $depth,
        bool $skip_impossible_else,
    ): array {
        $actions = self::getActions($stmt->stmts, $nodes, $depth, $skip_impossible_else);

        foreach ($stmt->elseifs as $elseif) {
            $actions += self::getActions($elseif->stmts, $nodes, $depth, $skip_impossible_else);
        }

        return $actions + match (true) {
            $stmt->else !== null => self::getActions($stmt->else->stmts, $nodes, $depth, $skip_impossible_else),
            $skip_impossible_else && $nodes?->isImplicitElseImpossible($stmt) => [self::ACTION_END => true],
            default => [self::ACTION_NONE => true],
        };
    }

    /**
     * @return non-empty-array<string, true>
     */
    private static function getSwitchActions(
        PhpParser\Node\Stmt\Switch_ $stmt,
        ?NodeDataProvider $nodes,
        int $depth,
        bool $skip_impossible_else,
    ): array {
        $actions = [];
        $last_case_actions = [];
        $always_enters_a_case = (bool) $stmt->getAttribute('allMatched', false);

        foreach ($stmt->cases as $case) {
            $last_case_actions = self::getActions($case->stmts, $nodes, $depth + 1, $skip_impossible_else);
            $actions += $last_case_actions;
            $always_enters_a_case = $always_enters_a_case || !$case->cond;
        }

        $break = self::ACTION_BREAK . ':' . $depth;
        $continue = self::ACTION_CONTINUE . ':' . $depth;

        // the end of a case that is not the last one is the start of the next one
        $end_is_reached = !$always_enters_a_case
            || !$last_case_actions
            || isset($last_case_actions[self::ACTION_NONE])
            || isset($actions[$break])
            || isset($actions[$continue]);

        unset($actions[self::ACTION_NONE], $actions[$break], $actions[$continue]);

        return $end_is_reached || !$actions ? $actions + [self::ACTION_NONE => true] : $actions;
    }

    /**
     * @return non-empty-array<string, true>
     */
    private static function getLoopActions(
        PhpParser\Node\Stmt\Foreach_|PhpParser\Node\Stmt\For_|PhpParser\Node\Stmt\While_|PhpParser\Node\Stmt\Do_ $stmt,
        ?NodeDataProvider $nodes,
        int $depth,
        bool $skip_impossible_else,
    ): array {
        $actions = self::getActions($stmt->stmts, $nodes, $depth + 1, $skip_impossible_else);

        $break = self::ACTION_BREAK . ':' . $depth;
        $continue = self::ACTION_CONTINUE . ':' . $depth;

        $has_break = isset($actions[$break]);
        $reaches_the_condition = isset($actions[self::ACTION_NONE]) || isset($actions[$continue]);

        unset($actions[self::ACTION_NONE], $actions[$break], $actions[$continue]);

        $end_is_reached = $has_break
            || !(self::isConditionAlwaysTrue($stmt, $nodes)
                || (!$reaches_the_condition
                    && ($stmt instanceof PhpParser\Node\Stmt\Do_ || $stmt->getAttribute('alwaysEntered', false))))
            || self::containsGoto($stmt->stmts);

        if ($end_is_reached) {
            return $actions + [self::ACTION_NONE => true];
        }

        // a loop nothing leaves never ends
        return $actions ?: [self::ACTION_END => true];
    }

    private static function isConditionAlwaysTrue(
        PhpParser\Node\Stmt\Foreach_|PhpParser\Node\Stmt\For_|PhpParser\Node\Stmt\While_|PhpParser\Node\Stmt\Do_ $stmt,
        ?NodeDataProvider $nodes,
    ): bool {
        if (!$nodes || $stmt instanceof PhpParser\Node\Stmt\Foreach_) {
            return false;
        }

        if ($stmt instanceof PhpParser\Node\Stmt\For_) {
            if (!$stmt->cond) {
                return true;
            }

            // only the last of the comma separated conditions decides whether the loop goes on
            $cond = $stmt->cond[array_key_last($stmt->cond)];
        } else {
            $cond = $stmt->cond;
        }

        return (bool) $nodes->getType($cond)?->isAlwaysTruthy();
    }

    /**
     * @return non-empty-array<string, true>
     */
    private static function getTryActions(
        PhpParser\Node\Stmt\TryCatch $stmt,
        ?NodeDataProvider $nodes,
        int $depth,
        bool $skip_impossible_else,
    ): array {
        $finally_actions = self::getActions($stmt->finally->stmts ?? [], $nodes, $depth, $skip_impossible_else);

        // a finally that always leaves replaces how the try and the catches leave
        if (!isset($finally_actions[self::ACTION_NONE])) {
            return $finally_actions;
        }

        $actions = self::getActions($stmt->stmts, $nodes, $depth, $skip_impossible_else);

        foreach ($stmt->catches as $catch) {
            $actions += self::getActions($catch->stmts, $nodes, $depth, $skip_impossible_else);
        }

        unset($finally_actions[self::ACTION_NONE]);

        return $actions + $finally_actions;
    }

    /**
     * @param   array<PhpParser\Node> $stmts
     */
    public static function onlyThrowsOrExits(NodeTypeProvider $type_provider, array $stmts): bool
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Expression
                && ($stmt->expr instanceof PhpParser\Node\Expr\Exit_
                    || $stmt->expr instanceof PhpParser\Node\Expr\Throw_
                    || $type_provider->getType($stmt->expr)?->isNever())
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<PhpParser\Node> $stmts
     * @psalm-mutation-free
     */
    public static function onlyThrows(array $stmts): bool
    {
        $stmt = count($stmts) === 1 ? reset($stmts) : null;

        return $stmt instanceof PhpParser\Node\Stmt\Expression && $stmt->expr instanceof PhpParser\Node\Expr\Throw_;
    }
}
