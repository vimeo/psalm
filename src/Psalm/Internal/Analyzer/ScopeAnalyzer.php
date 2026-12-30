<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\NodeFinder;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\NodeTypeProvider;
use Psalm\Type\Union;

use function array_any;
use function array_intersect_key;
use function array_key_last;
use function array_keys;
use function count;
use function in_array;
use function reset;
use function str_starts_with;
use function strlen;
use function substr;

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
    /** a goto to a label before the statements, `JUMP_BACK:start` inside this class */
    public const ACTION_JUMP_BACK = 'JUMP_BACK';
    /** on a goto that jumps back: the offset of its label, see StatementsAnalyzer::markJumpsBack() */
    public const LABEL_OFFSET_ATTRIBUTE = 'jumpsBackTo';
    /** an exit, which runs no finally; the caller gets ACTION_END */
    private const ACTION_EXIT = 'EXIT';
    /** with the name of the label, as `GOTO:end` */
    private const ACTION_GOTO = 'GOTO';
    /** no way out, but the place of a label a goto may go to, as `LABEL:end` */
    private const LABEL = 'LABEL';

    /**
     * Whether a goto is somewhere in the statements, whatever the place of its label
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
     * @param bool $is_analysed false before the statements are analysed: which loops they always enter and which
     *                          switches always match is not known, or is what an earlier analysis said (another pass
     *                          of a loop around them, another class using the trait)
     * @return list<string> the ACTION_* constants
     * @psalm-capabilities read-props
     */
    public static function getControlActions(
        array $stmts,
        ?NodeDataProvider $nodes,
        array $break_types,
        bool $return_is_exit = true,
        bool $skip_impossible_else = false,
        bool $is_analysed = true,
    ): array {
        $actions = self::getActions($stmts, $nodes, count($break_types), $skip_impossible_else, $is_analysed);

        foreach ($actions as $action => $_) {
            if (str_starts_with($action, self::ACTION_GOTO . ':')) {
                // the label may be right after the statements
                if (!isset($actions[self::LABEL . substr($action, strlen(self::ACTION_GOTO))])) {
                    $actions[self::ACTION_NONE] = true;
                }

                unset($actions[$action]);
            } elseif (str_starts_with($action, self::ACTION_JUMP_BACK . ':')) {
                if (!isset($actions[self::LABEL . substr($action, strlen(self::ACTION_JUMP_BACK))])) {
                    $actions[self::ACTION_JUMP_BACK] = true;
                }

                unset($actions[$action]);
            }
        }

        foreach ($actions as $action => $_) {
            if (str_starts_with($action, self::LABEL . ':')) {
                unset($actions[$action]);
            }
        }

        // gotos that stay in the statements never end
        if (!$actions || isset($actions[self::ACTION_EXIT])) {
            unset($actions[self::ACTION_EXIT]);
            $actions[self::ACTION_END] = true;
        }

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
     * $depth loops and switches around them is `BREAK:n` or `CONTINUE:n`, 0 being the outermost one. A goto is
     * `GOTO:label`, or `JUMP_BACK:label`, and the labels are there too, as `LABEL:label`.
     *
     * @param array<PhpParser\Node> $stmts
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getActions(
        array $stmts,
        ?NodeDataProvider $nodes,
        int $depth,
        bool $skip_impossible_else,
        bool $is_analysed,
    ): array {
        $actions = [];
        $end_is_reached = true;

        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Label) {
                // a goto anywhere in the function may go to it
                $end_is_reached = true;
                $actions[self::LABEL . ':' . $stmt->name->name] = true;
            }

            if (!$end_is_reached) {
                continue;
            }

            $stmt_actions = match (true) {
                $stmt instanceof PhpParser\Node\Stmt\Expression => self::getExpressionActions($stmt, $nodes),
                $stmt instanceof PhpParser\Node\Stmt\Return_ => self::getReturnActions($stmt, $nodes),
                $stmt instanceof PhpParser\Node\Stmt\If_
                    => self::getIfActions($stmt, $nodes, $depth, $skip_impossible_else, $is_analysed),
                $stmt instanceof PhpParser\Node\Stmt\Foreach_,
                $stmt instanceof PhpParser\Node\Stmt\For_,
                $stmt instanceof PhpParser\Node\Stmt\While_,
                $stmt instanceof PhpParser\Node\Stmt\Do_
                    => self::getLoopActions($stmt, $nodes, $depth, $skip_impossible_else, $is_analysed),
                $stmt instanceof PhpParser\Node\Stmt\Break_,
                $stmt instanceof PhpParser\Node\Stmt\Continue_ => self::getJumpActions($stmt, $depth),
                $stmt instanceof PhpParser\Node\Stmt\TryCatch
                    => self::getTryActions($stmt, $nodes, $depth, $skip_impossible_else, $is_analysed),
                $stmt instanceof PhpParser\Node\Stmt\Switch_
                    => self::getSwitchActions($stmt, $nodes, $depth, $skip_impossible_else, $is_analysed),
                $stmt instanceof PhpParser\Node\Stmt\Block
                    => self::getActions($stmt->stmts, $nodes, $depth, $skip_impossible_else, $is_analysed),
                $stmt instanceof PhpParser\Node\Stmt\Goto_ => [
                    ($stmt->hasAttribute(self::LABEL_OFFSET_ATTRIBUTE) ? self::ACTION_JUMP_BACK : self::ACTION_GOTO)
                        . ':' . $stmt->name->name => true,
                ],
                default => [self::ACTION_NONE => true],
            };

            $end_is_reached = isset($stmt_actions[self::ACTION_NONE]);
            unset($stmt_actions[self::ACTION_NONE]);
            $actions += $stmt_actions;
        }

        if ($end_is_reached) {
            $actions[self::ACTION_NONE] = true;
        }

        return $actions;
    }

    /**
     * @return non-empty-array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getExpressionActions(
        PhpParser\Node\Stmt\Expression $stmt,
        ?NodeDataProvider $nodes,
    ): array {
        if ($stmt->expr instanceof PhpParser\Node\Expr\Exit_) {
            return [self::ACTION_EXIT => true];
        }

        // a call of a function that always exits is an exit itself
        $exits = $stmt->expr instanceof PhpParser\Node\Expr\Throw_
            || self::neverReturns($nodes?->getType($stmt->expr));

        return [$exits ? self::ACTION_END : self::ACTION_NONE => true];
    }

    /**
     * @return non-empty-array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getReturnActions(PhpParser\Node\Stmt\Return_ $stmt, ?NodeDataProvider $nodes): array
    {
        // don't consider a return if the expression never returns (e.g. a throw inside a short closure)
        $exits = $stmt->expr && self::neverReturns($nodes?->getType($stmt->expr));

        return [$exits ? self::ACTION_END : self::ACTION_RETURN => true];
    }

    /**
     * @return non-empty-array<string, true>
     * @psalm-capabilities read-props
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
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getIfActions(
        PhpParser\Node\Stmt\If_ $stmt,
        ?NodeDataProvider $nodes,
        int $depth,
        bool $skip_impossible_else,
        bool $is_analysed,
    ): array {
        $actions = self::getActions($stmt->stmts, $nodes, $depth, $skip_impossible_else, $is_analysed);

        foreach ($stmt->elseifs as $elseif) {
            $actions += self::getActions($elseif->stmts, $nodes, $depth, $skip_impossible_else, $is_analysed);
        }

        return $actions + match (true) {
            $stmt->else !== null => self::getActions(
                $stmt->else->stmts,
                $nodes,
                $depth,
                $skip_impossible_else,
                $is_analysed,
            ),
            $skip_impossible_else && $nodes?->isImplicitElseImpossible($stmt) => [self::ACTION_END => true],
            default => [self::ACTION_NONE => true],
        };
    }

    /**
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getSwitchActions(
        PhpParser\Node\Stmt\Switch_ $stmt,
        ?NodeDataProvider $nodes,
        int $depth,
        bool $skip_impossible_else,
        bool $is_analysed,
    ): array {
        $actions = [];
        $last_case_actions = [];
        $always_enters_a_case = $is_analysed && $stmt->getAttribute('allMatched', false);

        foreach ($stmt->cases as $case) {
            $last_case_actions = self::getActions(
                $case->stmts,
                $nodes,
                $depth + 1,
                $skip_impossible_else,
                $is_analysed,
            );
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
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getLoopActions(
        PhpParser\Node\Stmt\Foreach_|PhpParser\Node\Stmt\For_|PhpParser\Node\Stmt\While_|PhpParser\Node\Stmt\Do_ $stmt,
        ?NodeDataProvider $nodes,
        int $depth,
        bool $skip_impossible_else,
        bool $is_analysed,
    ): array {
        $actions = self::getActions($stmt->stmts, $nodes, $depth + 1, $skip_impossible_else, $is_analysed);

        $break = self::ACTION_BREAK . ':' . $depth;
        $continue = self::ACTION_CONTINUE . ':' . $depth;

        $has_break = isset($actions[$break]);
        $reaches_the_condition = isset($actions[self::ACTION_NONE]) || isset($actions[$continue]);

        unset($actions[self::ACTION_NONE], $actions[$break], $actions[$continue]);

        $end_is_reached = $has_break
            || !(self::isConditionAlwaysTrue($stmt, $nodes)
                || (!$reaches_the_condition
                    && ($stmt instanceof PhpParser\Node\Stmt\Do_
                        || ($is_analysed && $stmt->getAttribute('alwaysEntered', false)))));

        if ($end_is_reached) {
            return $actions + [self::ACTION_NONE => true];
        }

        // a loop nothing leaves never ends
        return $actions ?: [self::ACTION_END => true];
    }

    /**
     * @psalm-capabilities read-props
     */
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
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getTryActions(
        PhpParser\Node\Stmt\TryCatch $stmt,
        ?NodeDataProvider $nodes,
        int $depth,
        bool $skip_impossible_else,
        bool $is_analysed,
    ): array {
        $actions = self::getActions($stmt->stmts, $nodes, $depth, $skip_impossible_else, $is_analysed);

        foreach ($stmt->catches as $catch) {
            $actions += self::getActions($catch->stmts, $nodes, $depth, $skip_impossible_else, $is_analysed);
        }

        if (!$stmt->finally || $actions === [self::ACTION_EXIT => true]) {
            return $actions;
        }

        $finally_actions = self::getActions(
            $stmt->finally->stmts,
            $nodes,
            $depth,
            $skip_impossible_else,
            $is_analysed,
        );

        // a finally that always leaves replaces how the try and the catches leave
        if (!isset($finally_actions[self::ACTION_NONE])) {
            return $finally_actions + array_intersect_key($actions, [self::ACTION_EXIT => true]);
        }

        unset($finally_actions[self::ACTION_NONE]);

        return $actions + $finally_actions;
    }

    /**
     * @param   array<PhpParser\Node> $stmts
     */
    public static function onlyThrowsOrExits(NodeTypeProvider $type_provider, array $stmts): bool
    {
        return array_any(
            $stmts,
            static fn(PhpParser\Node $stmt): bool => $stmt instanceof PhpParser\Node\Stmt\Expression
                && ($stmt->expr instanceof PhpParser\Node\Expr\Exit_
                    || $stmt->expr instanceof PhpParser\Node\Expr\Throw_
                    || self::neverReturns($type_provider->getType($stmt->expr))),
        );
    }

    /**
     * Whether an expression of the type never returns: PHP doesn't check what only a docblock says has no value
     *
     * @psalm-pure
     */
    public static function neverReturns(?Union $type): bool
    {
        return $type !== null && $type->isNever() && ($type->flags & Union::KIND_FROM_DOCBLOCK) === 0;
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
