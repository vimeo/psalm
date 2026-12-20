<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\NodeFinder;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\NodeTypeProvider;

use function array_any;
use function array_diff;
use function array_filter;
use function array_key_last;
use function array_keys;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function in_array;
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
    /** with the number of switches inside the one it leaves, as `LEAVE_ENCLOSING_SWITCH:1` */
    private const ACTION_LEAVE_ENCLOSING_SWITCH = 'LEAVE_ENCLOSING_SWITCH';
    public const ACTION_LEAVE_LOOP = 'LEAVE_LOOP';
    public const ACTION_NONE = 'NONE';
    public const ACTION_RETURN = 'RETURN';

    /**
     * @psalm-pure
     */
    private static function leavesAnEnclosingSwitch(string $action): bool
    {
        return str_starts_with($action, self::ACTION_LEAVE_ENCLOSING_SWITCH . ':');
    }

    /**
     * The actions of the cases of a switch as the statements around the switch see them: one that leaves the switch
     * around it leaves that switch's case
     *
     * @param array<string> $actions
     * @return list<string>
     * @psalm-pure
     */
    private static function outOfTheSwitch(array $actions): array
    {
        $outer_actions = [];

        foreach ($actions as $action) {
            if (self::leavesAnEnclosingSwitch($action)) {
                $switches_inside = (int) substr($action, strlen(self::ACTION_LEAVE_ENCLOSING_SWITCH) + 1) - 1;
                $action = $switches_inside === 0
                    ? self::ACTION_LEAVE_SWITCH
                    : self::ACTION_LEAVE_ENCLOSING_SWITCH . ':' . $switches_inside;
            }

            $outer_actions[] = $action;
        }

        return array_values(array_unique($outer_actions));
    }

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
     * @param list<'loop'|'switch'|'outer_switch'> $break_types an outer switch is one around the switch whose
     *                                                         case actions these are
     * @param bool $return_is_exit Exit and Throw statements are treated differently from return if this is false
     * @param bool $skip_impossible_else treat the missing else of an if whose conditions matched every value
     *                                   (see NodeDataProvider::isImplicitElseImpossible()) as leaving
     * @return list<string> the ACTION_* constants, and an action that leaves a switch around the innermost one
     * @psalm-suppress ComplexMethod nothing much we can do
     */
    public static function getControlActions(
        array $stmts,
        ?NodeDataProvider $nodes,
        array $break_types,
        bool $return_is_exit = true,
        bool $skip_impossible_else = false,
    ): array {
        if (empty($stmts)) {
            return [self::ACTION_NONE];
        }

        $control_actions = [];

        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Return_ ||
                ($stmt instanceof PhpParser\Node\Stmt\Expression
                 && ($stmt->expr instanceof PhpParser\Node\Expr\Exit_
                     || $stmt->expr instanceof PhpParser\Node\Expr\Throw_))
            ) {
                if (!$return_is_exit && $stmt instanceof PhpParser\Node\Stmt\Return_) {
                    $stmt_return_type = null;
                    if ($nodes && $stmt->expr) {
                        $stmt_return_type = $nodes->getType($stmt->expr);
                    }

                    // don't consider a return if the expression never returns (e.g. a throw inside a short closure)
                    if ($stmt_return_type && $stmt_return_type->isNever()) {
                        return array_values(array_unique([...$control_actions, self::ACTION_END]));
                    }

                    return array_values(array_unique([...$control_actions, self::ACTION_RETURN]));
                }

                return array_values(array_unique([...$control_actions, self::ACTION_END]));
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Expression) {
                // This allows calls to functions that always exit to act as exit statements themselves
                if ($nodes
                    && ($stmt_expr_type = $nodes->getType($stmt->expr))
                    && $stmt_expr_type->isNever()
                ) {
                    return array_values(array_unique([...$control_actions, self::ACTION_END]));
                }

                continue;
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Break_
                || $stmt instanceof PhpParser\Node\Stmt\Continue_
            ) {
                $is_break = $stmt instanceof PhpParser\Node\Stmt\Break_;

                $index = !$stmt->num
                    ? count($break_types) - 1
                    : ($stmt->num instanceof PhpParser\Node\Scalar\Int_
                        ? count($break_types) - $stmt->num->value
                        : null);

                if ($break_types && $index !== null && $index >= 0) {
                    if ($break_types[$index] === 'switch') {
                        // the switches inside the one it leaves pass it on, one level each
                        $switches_inside = count(array_keys(array_slice($break_types, $index + 1), 'switch', true));

                        return [
                            ...$control_actions,
                            $switches_inside === 0
                                ? self::ACTION_LEAVE_SWITCH
                                : self::ACTION_LEAVE_ENCLOSING_SWITCH . ':' . $switches_inside,
                        ];
                    }

                    // `continue N` of a switch leaves it like `break N`, beyond the switch of the case
                    if ($break_types[$index] === 'outer_switch') {
                        return array_values(array_unique([...$control_actions, self::ACTION_BREAK]));
                    }

                    if ($is_break && $break_types[$index] === 'loop') {
                        return [...$control_actions, self::ACTION_LEAVE_LOOP];
                    }

                    return array_values($control_actions);
                }

                return array_values(array_unique([
                    ...$control_actions,
                    $is_break ? self::ACTION_BREAK : self::ACTION_CONTINUE,
                ]));
            }

            if ($stmt instanceof PhpParser\Node\Stmt\If_) {
                $if_statement_actions = self::getControlActions(
                    $stmt->stmts,
                    $nodes,
                    $break_types,
                    $return_is_exit,
                    $skip_impossible_else,
                );

                $all_leave = !array_any(
                    $if_statement_actions,
                    static fn(string $action): bool => $action === self::ACTION_NONE,
                );

                $else_statement_actions = match (true) {
                    $stmt->else !== null => self::getControlActions(
                        $stmt->else->stmts,
                        $nodes,
                        $break_types,
                        $return_is_exit,
                        $skip_impossible_else,
                    ),
                    $skip_impossible_else && $nodes?->isImplicitElseImpossible($stmt) => [self::ACTION_END],
                    default => [],
                };

                $all_leave = $all_leave
                    && $else_statement_actions
                    && !array_any(
                        $else_statement_actions,
                        static fn(string $action): bool => $action === self::ACTION_NONE,
                    );

                $all_elseif_actions = [];

                if ($stmt->elseifs) {
                    foreach ($stmt->elseifs as $elseif) {
                        $elseif_control_actions = self::getControlActions(
                            $elseif->stmts,
                            $nodes,
                            $break_types,
                            $return_is_exit,
                            $skip_impossible_else,
                        );

                        $all_leave = $all_leave
                            && !array_any(
                                $elseif_control_actions,
                                static fn(string $action): bool => $action === self::ACTION_NONE,
                            );

                        $all_elseif_actions = [...$elseif_control_actions, ...$all_elseif_actions];
                    }
                }

                if ($all_leave) {
                    return array_values(
                        array_unique([
                            ...$control_actions,
                            ...$if_statement_actions,
                            ...$else_statement_actions,
                            ...$all_elseif_actions,
                        ]),
                    );
                }

                $control_actions = array_filter(
                    [...$control_actions, ...$if_statement_actions, ...$else_statement_actions, ...$all_elseif_actions],
                    static fn(string $action): bool => $action !== self::ACTION_NONE,
                );
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Switch_) {
                $has_ended = false;
                $has_non_breaking_default = false;
                $has_default_terminator = false;

                $all_case_actions = [];
                $case_action_map = [];
                $escaping_case_actions = [];

                // Each case can be entered independently. Collect actions that escape the switch
                // before the reverse pass, which may stop at an ordinary break or fallthrough.
                foreach ($stmt->cases as $case_index => $case) {
                    $case_actions = self::getControlActions(
                        $case->stmts,
                        $nodes,
                        [...$break_types, 'switch'],
                        $return_is_exit,
                        $skip_impossible_else,
                    );
                    $case_action_map[$case_index] = $case_actions;
                    $escaping_case_actions = array_values(array_unique([
                        ...$escaping_case_actions,
                        ...array_filter(
                            $case_actions,
                            static fn(string $action): bool => in_array($action, [
                                self::ACTION_LEAVE_LOOP,
                                self::ACTION_BREAK,
                                self::ACTION_CONTINUE,
                                self::ACTION_END,
                                self::ACTION_RETURN,
                            ], true) || self::leavesAnEnclosingSwitch($action),
                        ),
                    ]));
                }

                // iterate backwards in a case statement
                for ($d = count($stmt->cases) - 1; $d >= 0; --$d) {
                    $case = $stmt->cases[$d];

                    $case_actions = $case_action_map[$d];

                    if (in_array(self::ACTION_LEAVE_SWITCH, $case_actions, true)) {
                        // Other cases may exit an enclosing loop or return.
                        $control_actions = array_values(array_unique([
                            ...$control_actions,
                            ...self::outOfTheSwitch(
                                array_diff([...$all_case_actions, ...$escaping_case_actions], [self::ACTION_NONE]),
                            ),
                        ]));

                        continue 2;
                    }

                    if (!$case->cond) {
                        $has_non_breaking_default = true;
                    }

                    // a case that leaves through an enclosing loop or switch never reaches the end of this one
                    $case_does_end = !array_filter(
                        $case_actions,
                        static fn(string $action): bool => !in_array(
                            $action,
                            [self::ACTION_END, self::ACTION_RETURN, self::ACTION_BREAK, self::ACTION_CONTINUE],
                            true,
                        ) && !self::leavesAnEnclosingSwitch($action),
                    );

                    if ($case_does_end) {
                        $has_ended = true;
                    }

                    $all_case_actions = array_values(array_unique([
                        ...$all_case_actions,
                        ...$case_actions,
                    ]));

                    if (!$case_does_end && !$has_ended) {
                        $control_actions = array_values(array_unique([
                            ...$control_actions,
                            ...self::outOfTheSwitch(
                                array_diff([...$all_case_actions, ...$escaping_case_actions], [self::ACTION_NONE]),
                            ),
                        ]));
                        continue 2;
                    }

                    if ($has_non_breaking_default && $case_does_end) {
                        $has_default_terminator = true;
                    }
                }

                $all_case_actions = self::outOfTheSwitch(array_values(array_unique(array_filter(
                    [...$all_case_actions, ...$escaping_case_actions],
                    static fn(string $action): bool => $action !== self::ACTION_NONE,
                ))));

                if ($has_default_terminator || $stmt->getAttribute('allMatched', false)) {
                    return array_values(array_unique([...$control_actions, ...$all_case_actions]));
                }

                $control_actions = array_values(array_unique([...$control_actions, ...$all_case_actions]));
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Do_
                || $stmt instanceof PhpParser\Node\Stmt\While_
                || $stmt instanceof PhpParser\Node\Stmt\Foreach_
                || $stmt instanceof PhpParser\Node\Stmt\For_
            ) {
                $loop_actions = self::getControlActions(
                    $stmt->stmts,
                    $nodes,
                    [...$break_types, 'loop'],
                    $return_is_exit,
                    $skip_impossible_else,
                );

                // what leaves an enclosing loop before this one, such as an earlier break of the loop whose body
                // this is, still does after it: only this loop's own LEAVE_LOOP stays inside it
                $enclosing_actions = $control_actions;

                $control_actions = array_filter(
                    [...$control_actions, ...$loop_actions],
                    static fn(string $action): bool => $action !== self::ACTION_NONE,
                );

                // a body that always runs and never reaches its end leaves nothing after the loop reachable;
                // a continue leaves no action, and break/continue N to an outer loop or a goto don't show up as
                // this loop's, so any of them rules this out
                if (!array_diff($loop_actions, [self::ACTION_END, self::ACTION_RETURN])
                    && ($stmt instanceof PhpParser\Node\Stmt\Do_
                        || $stmt->getAttribute('alwaysEntered', false))
                    && !(new NodeFinder())->findFirst(
                        $stmt->stmts,
                        static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\Break_
                            || $node instanceof PhpParser\Node\Stmt\Continue_
                            || $node instanceof PhpParser\Node\Stmt\Goto_,
                    )
                ) {
                    return array_values(array_unique($control_actions));
                }

                if (($stmt instanceof PhpParser\Node\Stmt\While_
                    || $stmt instanceof PhpParser\Node\Stmt\Do_)
                    && $nodes
                    && ($stmt_expr_type = $nodes->getType($stmt->cond))
                    && $stmt_expr_type->isAlwaysTruthy()
                    && !in_array(self::ACTION_LEAVE_LOOP, $control_actions, true)
                ) {
                    //infinite while loop that only return don't have an exit path
                    $have_exit_path = (bool)array_diff(
                        $control_actions,
                        [self::ACTION_END, self::ACTION_RETURN],
                    );

                    if (!$have_exit_path) {
                        // a loop nothing leaves and nothing returns from never ends
                        return array_values(array_unique($control_actions ?: [self::ACTION_END]));
                    }
                }

                if ($stmt instanceof PhpParser\Node\Stmt\For_
                    && $nodes
                    && !in_array(self::ACTION_LEAVE_LOOP, $control_actions, true)
                ) {
                    $is_infinite_loop = true;
                    if ($stmt->cond) {
                        // only the last of the comma separated conditions decides whether the loop goes on
                        $stmt_expr_type = $nodes->getType($stmt->cond[array_key_last($stmt->cond)]);
                        if (!$stmt_expr_type || !$stmt_expr_type->isAlwaysTruthy()) {
                            $is_infinite_loop = false;
                        }
                    }

                    if ($is_infinite_loop) {
                        //infinite while loop that only return don't have an exit path
                        $have_exit_path = (bool)array_diff(
                            $control_actions,
                            [self::ACTION_END, self::ACTION_RETURN],
                        );

                        if (!$have_exit_path) {
                            return array_values(array_unique($control_actions ?: [self::ACTION_END]));
                        }
                    }
                }

                $control_actions = [
                    ...$enclosing_actions,
                    ...array_filter(
                        $loop_actions,
                        static fn(string $action): bool => $action !== self::ACTION_NONE
                            && $action !== self::ACTION_LEAVE_LOOP,
                    ),
                ];
            }

            if ($stmt instanceof PhpParser\Node\Stmt\TryCatch) {
                $try_statement_actions = self::getControlActions(
                    $stmt->stmts,
                    $nodes,
                    $break_types,
                    $return_is_exit,
                    $skip_impossible_else,
                );

                $try_leaves = !array_any(
                    $try_statement_actions,
                    static fn(string $action): bool => $action === self::ACTION_NONE,
                );

                if ($stmt->catches) {
                    $all_leave = $try_leaves;
                    $all_catch_actions = [];

                    foreach ($stmt->catches as $catch) {
                        $catch_actions = self::getControlActions(
                            $catch->stmts,
                            $nodes,
                            $break_types,
                            $return_is_exit,
                            $skip_impossible_else,
                        );

                        $all_leave = $all_leave
                            && !array_any(
                                $catch_actions,
                                static fn(string $action): bool => $action === self::ACTION_NONE,
                            );

                        if (!$all_leave) {
                            $control_actions = [...$control_actions, ...$catch_actions];
                        } else {
                            $all_catch_actions = [...$all_catch_actions, ...$catch_actions];
                        }
                    }

                    if ($all_leave && $try_statement_actions !== [self::ACTION_NONE]) {
                        return array_values(
                            array_unique(
                                [...$control_actions, ...$try_statement_actions, ...$all_catch_actions],
                            ),
                        );
                    }
                } elseif ($try_leaves) {
                    return array_values(array_unique([...$control_actions, ...$try_statement_actions]));
                }

                if ($stmt->finally && $stmt->finally->stmts) {
                    $finally_statement_actions = self::getControlActions(
                        $stmt->finally->stmts,
                        $nodes,
                        $break_types,
                        $return_is_exit,
                        $skip_impossible_else,
                    );

                    if (!in_array(self::ACTION_NONE, $finally_statement_actions, true)) {
                        return [...array_filter(
                            $control_actions,
                            static fn(string $action): bool => $action !== self::ACTION_NONE,
                        ), ...$finally_statement_actions];
                    }
                }

                $control_actions = array_filter(
                    [...$control_actions, ...$try_statement_actions],
                    static fn(string $action): bool => $action !== self::ACTION_NONE,
                );
            }
        }

        $control_actions[] = self::ACTION_NONE;

        return array_values(array_unique($control_actions));
    }

    /**
     * @param   array<PhpParser\Node> $stmts
     */
    public static function onlyThrowsOrExits(NodeTypeProvider $type_provider, array $stmts): bool
    {
        if (empty($stmts)) {
            return false;
        }

        for ($i = count($stmts) - 1; $i >= 0; --$i) {
            $stmt = $stmts[$i];

            if ($stmt instanceof PhpParser\Node\Stmt\Expression
                && ($stmt->expr instanceof PhpParser\Node\Expr\Exit_
                    || $stmt->expr instanceof PhpParser\Node\Expr\Throw_)
            ) {
                return true;
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Expression) {
                $stmt_type = $type_provider->getType($stmt->expr);

                if ($stmt_type && $stmt_type->isNever()) {
                    return true;
                }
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
        $stmts_count = count($stmts);
        if ($stmts_count !== 1) {
            return false;
        }

        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Expression && $stmt->expr instanceof PhpParser\Node\Expr\Throw_) {
                return true;
            }
        }

        return false;
    }
}
