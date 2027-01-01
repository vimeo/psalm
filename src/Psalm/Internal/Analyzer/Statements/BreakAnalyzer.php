<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Scope\FinallyScope;
use Psalm\Internal\Scope\LoopScope;
use Psalm\Issue\ContinueOutsideLoop;
use Psalm\IssueBuffer;

use function array_diff_key;
use function array_filter;
use function array_slice;
use function count;

/**
 * @internal
 */
final class BreakAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Break_ $stmt,
        Context $context,
    ): void {
        $loop_scope = $context->loop_scope;

        $break_depth = self::getJumpDepth($statements_analyzer, $stmt, $context);
        [$target_index, $loops_between, $target_scope] = self::getJumpTarget($context, $break_depth);
        $targets_switch = $target_index >= 0 && $context->break_types[$target_index] === 'switch';

        if ($loop_scope) {
            $loop_scope->final_actions[] = $targets_switch && $loops_between === 0
                ? ScopeAnalyzer::ACTION_LEAVE_SWITCH
                : ScopeAnalyzer::ACTION_BREAK;
        }

        $loop_scope?->addPassingJump($context, $loops_between);

        if ($targets_switch) {
            // the case of the switch the break leaves, which a `break 2` or more reaches past the inner switches
            $case_scope = $context->case_scope;

            foreach (array_slice($context->break_types, $target_index + 1) as $break_type) {
                if ($break_type === 'switch') {
                    $case_scope = $case_scope?->outer_case_scope;
                }
            }

            if ($case_scope) {
                $case_scope->addBreak($context);
                self::addVarsToFinally($statements_analyzer, $context, $case_scope->finally_scope);
            }
        } else {
            // a break with more levels than there are is taken as one out of the innermost loop
            $target_scope ??= $loop_scope;

            if ($target_scope) {
                if ($target_scope !== $loop_scope) {
                    $target_scope->final_actions[] = ScopeAnalyzer::ACTION_BREAK;
                }

                $target_scope->addBreak($context);
                self::addVarsToFinally(
                    $statements_analyzer,
                    $context,
                    $target_scope->loop_parent_context->finally_scope,
                    $target_scope,
                );
            }
        }

        $context->has_returned = true;
    }

    /**
     * A finally the jump leaves sees what the variables hold there. One that the target is in too doesn't run on the
     * way, but the code after the target may throw, where the variables the try defines are not all known
     *
     * @param ?FinallyScope $finally_scope_of_target the finally the loop or switch the jump targets is in
     * @param ?LoopScope $target_loop the loop the jump lands in, which gets what the finally assigns (a switch case
     *     gets it through FinallyScope::$case_scopes)
     * @param bool $continues whether the jump goes on to the next iteration of $target_loop
     */
    public static function addVarsToFinally(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ?FinallyScope $finally_scope_of_target,
        ?LoopScope $target_loop = null,
        bool $continues = false,
    ): void {
        $finally_scope = $context->finally_scope;

        if ($target_loop !== null && $finally_scope !== null && $finally_scope !== $finally_scope_of_target) {
            $finally_scope->jump_targets[] = [$target_loop, $continues];
        }

        $finally_scope?->addVarsAtExit(
            $finally_scope === $finally_scope_of_target
                ? array_diff_key($context->vars_in_scope, $finally_scope->vars_before_try)
                : $context->vars_in_scope,
            $statements_analyzer->codebase,
        );
    }

    /**
     * The number of levels `break N` / `continue N` leaves, reporting more levels than there are
     */
    public static function getJumpDepth(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Break_|PhpParser\Node\Stmt\Continue_ $stmt,
        Context $context,
    ): int {
        $depth = $stmt->num instanceof PhpParser\Node\Scalar\Int_ ? $stmt->num->value : 1;

        if ($context->break_types && $depth > count($context->break_types)) {
            $keyword = $stmt instanceof PhpParser\Node\Stmt\Break_ ? 'break' : 'continue';

            IssueBuffer::maybeAdd(
                new ContinueOutsideLoop(
                    'Cannot \'' . $keyword . '\' ' . $depth . ' levels, only ' . count($context->break_types)
                        . ' enclosing loop or switch structure(s)',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSource()->getSuppressedIssues(),
            );
        }

        return $depth;
    }

    /**
     * Where `break N` / `continue N` lands: the index in `$context->break_types` of the loop or switch it targets
     * (negative when there are fewer than N levels), how many loops it leaves on the way, the innermost one
     * included unless it is the target, and the scope of the loop it targets (null if it targets a switch or
     * there are fewer than N levels).
     *
     * @return array{int, int, ?LoopScope}
     * @psalm-capabilities read-props
     */
    public static function getJumpTarget(Context $context, int $depth): array
    {
        $target_index = count($context->break_types) - $depth;

        if ($target_index < 0) {
            return [$target_index, 0, null];
        }

        $loops_between = count(array_filter(
            array_slice($context->break_types, $target_index + 1),
            static fn(string $break_type): bool => $break_type === 'loop',
        ));

        if ($context->break_types[$target_index] !== 'loop') {
            return [$target_index, $loops_between, null];
        }

        $target_scope = $context->loop_scope;

        for ($i = 0; $i < $loops_between && $target_scope; $i++) {
            $target_scope = $target_scope->loop_parent_context->loop_scope;
        }

        return [$target_index, $loops_between, $target_scope];
    }
}
