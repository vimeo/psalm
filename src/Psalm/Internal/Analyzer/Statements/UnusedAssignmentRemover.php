<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use Closure;
use PhpParser;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\AssertionsFromInheritanceResolver;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\PhpVisitor\CheckTrivialExprVisitor;
use Psalm\Internal\PhpVisitor\RemainingVariableReadsVisitor;
use Psalm\NodeTypeProvider;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\MethodStorage;

use function count;
use function preg_match;
use function rtrim;
use function spl_object_id;
use function str_ends_with;
use function strlen;
use function substr;

/**
 * @internal
 */
final class UnusedAssignmentRemover
{
    /**
     * Whether a call can be removed with the assignment of its result, see markCall()
     */
    public const REMOVABLE_CALL_ATTRIBUTE = 'removable_call';

    /**
     * Records whether an analysis of the call found that it does nothing but return a value. The same call is analysed
     * for each pass of a loop and each path to a `finally`: one analysis where it may have an effect is enough to keep
     * it.
     */
    public static function markCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall|PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\New_ $call,
        bool $may_have_effect,
    ): void {
        // collecting initializations doesn't look at the purity of the calls
        if (!$statements_analyzer->codebase->alter_code || $context->collect_initializations) {
            return;
        }

        $callee = $call instanceof PhpParser\Node\Expr\New_ ? $call->class : $call->name;

        // `if ($f !== null) { $f(); }` in the first pass of a loop that sets `$f` later: the call doesn't run
        if ($callee instanceof PhpParser\Node\Expr
            && $statements_analyzer->node_data->getType($callee)?->isNever()
        ) {
            return;
        }

        $call->setAttribute(
            self::REMOVABLE_CALL_ATTRIBUTE,
            !$may_have_effect && $call->getAttribute(self::REMOVABLE_CALL_ATTRIBUTE, true),
        );
    }

    /**
     * Whether a method or constructor that changes nothing may still be called for something else than its result: to
     * write an argument passed by reference, to stop there, or to check its arguments
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    public static function isCalledForAnEffect(
        Codebase $codebase,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        array $args,
    ): bool {
        return $method_storage->throws !== []
            || $method_storage->return_type?->isNever()
            || $method_storage->signature_return_type?->isNever()
            || AssertionsFromInheritanceResolver::resolve($codebase, $method_storage, $class_storage)[0] !== []
            || ArgumentsAnalyzer::passesByReference($method_storage->params, $args);
    }

    /**
     * Removes the assignments to unused variables at $assignments: for each, the whole statement if its value has no
     * side effect, otherwise only the `$var = ` before the value. An assignment that is neither a statement nor the
     * value of another assignment is left alone, and so is one that code left by the fixes may still read: a value kept
     * for its side effect, or a write to an item or a property.
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param list<array{string, CodeLocation}> $assignments the variable and where it is assigned
     * @param Closure(PhpParser\Node\Expr\Variable):bool $is_used_write whether the value a write gives the
     *                                                                  variable is used afterwards
     */
    public static function removeAssignments(
        Codebase $codebase,
        array $stmts,
        array $assignments,
        Closure $is_used_write,
        NodeTypeProvider $node_data,
    ): void {
        $removals = [];

        foreach ($assignments as [$var_id, $var_location]) {
            $removal = self::getRemoval($stmts, $var_id, $var_location, $is_used_write);

            if ($removal !== null) {
                $removals[DataFlowNode::getForAssignment($var_id, $var_location)->id] = $removal;
            }
        }

        // keeping an assignment keeps what its value reads
        do {
            $removed_stmts = [];
            $removed_assignments = [];

            foreach ($removals as $removal) {
                if ($removal['removes_statement']) {
                    $removed_stmts[spl_object_id($removal['stmt'])] = true;
                } elseif ($removal['assignment'] !== null) {
                    $removed_assignments[spl_object_id($removal['assignment'])] = true;
                }
            }

            $visitor = new RemainingVariableReadsVisitor($node_data, $removed_stmts, $removed_assignments);
            (new PhpParser\NodeTraverser($visitor))->traverse($stmts);

            $removal_count = count($removals);

            foreach ($removals as $assignment_id => $removal) {
                if (isset($visitor->assignment_ids[$assignment_id]) || isset($visitor->var_ids[$removal['var_id']])) {
                    unset($removals[$assignment_id]);
                }
            }
        } while (count($removals) !== $removal_count);

        foreach ($removals as $removal) {
            ['location' => $var_location, 'stmt' => $stmt, 'assignment' => $assignment] = $removal;

            if ($assignment === null) {
                continue;
            }

            $contents = $codebase->file_provider->getContents($var_location->file_path);

            if ($assignment === $stmt->expr) {
                $statement_removal = self::getStatementRemoval($contents, $stmt);

                if ($removal['removes_statement']) {
                    FileManipulationBuffer::add($var_location->file_path, [$statement_removal]);

                    continue;
                }

                // for another class using the trait, the value may have no effect
                FileManipulationBuffer::veto($var_location->file_path, $statement_removal);
            }

            FileManipulationBuffer::add(
                $var_location->file_path,
                self::getVariableRemoval($contents, $assignment, $removal['is_value_used']),
            );
        }
    }

    /**
     * How the assignment to the unused variable at $var_location is removed, or null if it isn't: the assignment
     * (null when the fix of the first assignment of the statement removes it), and whether the whole statement is
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param Closure(PhpParser\Node\Expr\Variable):bool $is_used_write
     * @return array{
     *     var_id: string,
     *     location: CodeLocation,
     *     stmt: PhpParser\Node\Stmt\Expression,
     *     assignment: Assign|AssignOp|AssignRef|null,
     *     removes_statement: bool,
     *     is_value_used: bool,
     * }|null
     */
    private static function getRemoval(
        array $stmts,
        string $var_id,
        CodeLocation $var_location,
        Closure $is_used_write,
    ): ?array {
        $stmt = self::findExpressionStatement($stmts, $var_location->raw_file_start);

        if ($stmt === null) {
            return null;
        }

        $assignment = $stmt->expr;

        // the value an increment or a decrement gives the variable is all the statement does
        if (($assignment instanceof PhpParser\Node\Expr\PreInc
                || $assignment instanceof PhpParser\Node\Expr\PostInc
                || $assignment instanceof PhpParser\Node\Expr\PreDec
                || $assignment instanceof PhpParser\Node\Expr\PostDec)
            && $assignment->var instanceof PhpParser\Node\Expr\Variable
            && $assignment->var->getStartFilePos() === $var_location->raw_file_start
        ) {
            FileManipulationBuffer::add($var_location->file_path, [self::getStatementRemoval(
                $codebase->file_provider->getContents($var_location->file_path),
                $stmt,
            )]);

            return;
        }

        $is_value_used = false;

        while (self::isAssignment($assignment)) {
            $var = $assignment->var;

            if ($var instanceof PhpParser\Node\Expr\Variable
                && $var->getStartFilePos() === $var_location->raw_file_start
            ) {
                $is_first = $assignment === $stmt->expr;

                return [
                    'var_id' => $var_id,
                    'location' => $var_location,
                    'stmt' => $stmt,
                    // the fix of the first assignment removes the whole statement
                    'assignment' => !$is_first && self::isTrivial($stmt->expr, $is_used_write) ? null : $assignment,
                    'removes_statement' => $is_first && self::isTrivial($assignment->expr, $is_used_write),
                    'is_value_used' => $is_value_used,
                ];
            }

            $is_value_used = $is_value_used
                || !$var instanceof PhpParser\Node\Expr\Variable
                || $is_used_write($var);

            $assignment = $assignment->expr;
        }

        return null;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     * @psalm-capabilities read-props
     */
    private static function findExpressionStatement(array $stmts, int $position): ?PhpParser\Node\Stmt\Expression
    {
        foreach ($stmts as $stmt) {
            if ($stmt->getStartFilePos() <= $position && $position <= $stmt->getEndFilePos()) {
                return $stmt instanceof PhpParser\Node\Stmt\Expression
                    ? $stmt
                    : self::findExpressionStatement(StatementsAnalyzer::getNestedStatements($stmt), $position);
            }
        }

        return null;
    }

    /**
     * @psalm-assert-if-true Assign|AssignOp|AssignRef $expr
     * @psalm-pure
     */
    private static function isAssignment(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof Assign || $expr instanceof AssignOp || $expr instanceof AssignRef;
    }

    /**
     * @param Closure(PhpParser\Node\Expr\Variable):bool $is_used_write
     */
    private static function isTrivial(PhpParser\Node\Expr $expr, Closure $is_used_write): bool
    {
        $visitor = new CheckTrivialExprVisitor($is_used_write);

        (new PhpParser\NodeTraverser($visitor))->traverse([$expr]);

        return !$visitor->hasNonTrivialExpr();
    }

    /**
     * @psalm-pure
     */
    private static function getStatementRemoval(
        string $contents,
        PhpParser\Node\Stmt\Expression $stmt,
    ): FileManipulation {
        $start = $stmt->getStartFilePos();
        $code = substr($contents, $start, $stmt->getEndFilePos() + 1 - $start);

        // a closing tag that ends the statement is part of it, with the newline after it
        if (!str_ends_with($code, ';')) {
            $code = substr(rtrim($code), 0, -strlen('?>'));
        }

        $code_before = rtrim(substr($contents, 0, ($stmt->getComments()[0] ?? $stmt)->getStartFilePos()));

        // the body of an `if`, `else` or loop without braces: the next statement would become the body
        $is_body = preg_match('/(?:\)|\b(?:else|do))$/iD', substr($code_before, -5)) === 1;

        return new FileManipulation($start, $start + strlen($code), $is_body ? '{}' : '', false, !$is_body);
    }

    /**
     * Removes `$var = ` and keeps the value. An operator is kept (`$var ??= ` becomes `$var ?? `) when the value
     * depends on it: that of `??=` is evaluated only if the variable is null.
     *
     * @return list<FileManipulation>
     * @psalm-capabilities read-props
     */
    private static function getVariableRemoval(
        string $contents,
        Assign|AssignOp|AssignRef $assignment,
        bool $is_value_used,
    ): array {
        $value = $assignment->expr;
        $var_end = $assignment->var->getEndFilePos() + 1;
        $code_before_value = substr($contents, $var_end, $value->getStartFilePos() - $var_end);

        $gap = '(?:\s+|/\*.*?\*/|(?://|\#)[^\n]*\n)*';

        if (!preg_match(
            '~^(' . $gap . ')([^\s=]*)=(\s*)(?:' . $gap . '&\s*)?~s',
            $code_before_value,
            $matches,
        )) {
            return [];
        }

        [$assignment_operator, $code_before_operator, $operator, $whitespace] = $matches;

        $is_coalesce = $assignment instanceof AssignOp\Coalesce;

        if (!$is_coalesce && !($is_value_used && $assignment instanceof AssignOp)) {
            return [new FileManipulation(
                $assignment->var->getStartFilePos(),
                $var_end + strlen($assignment_operator),
                '',
            )];
        }

        // `$x -= $y -= 1` needs parentheses that depend on what the fix of the second assignment leaves
        if (!$is_coalesce && self::isAssignment($value)) {
            return [];
        }

        $operator_start = $var_end + strlen($code_before_operator);

        $manipulations = [new FileManipulation(
            $operator_start,
            $operator_start + strlen($operator) + 1,
            // `$x-=-1` must not become `$x--1`
            $whitespace === '' ? $operator . ' ' : $operator,
        )];

        // the fix of the other assignments of a chain may leave their value right after the operator
        while (self::isAssignment($value)) {
            $value = $value->expr;
        }

        $start = $value->getStartFilePos();

        // an assignment binds looser than any operator
        if (($value instanceof PhpParser\Node\Expr\BinaryOp
                || $value instanceof PhpParser\Node\Expr\Instanceof_
                || $value instanceof PhpParser\Node\Expr\Ternary)
            && !str_ends_with(rtrim(substr($contents, 0, $start)), '(')
        ) {
            $end = $value->getEndFilePos() + 1;

            $manipulations[] = new FileManipulation($start, $start, '(');
            $manipulations[] = new FileManipulation($end, $end, ')');
        }

        return $manipulations;
    }
}
