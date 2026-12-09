<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Issue\RedundantNullsafeOperator;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualIdentical;
use Psalm\Node\Expr\VirtualConstFetch;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualPropertyFetch;
use Psalm\Node\Expr\VirtualTernary;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\VirtualName;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;

use function array_all;
use function is_string;

/**
 * @internal
 */
final class NullsafeAnalyzer
{
    private const ISSET_CHAIN_ATTRIBUTE = 'issetChain';

    /**
     * Whether the receiver is a place that keeps its value: a property, a static property or an item of an array.
     * Other receivers (an assignment, a call, an item of an ArrayAccess object) are evaluated once into the
     * temporary variable.
     */
    private static function isStoredInPlace(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr $expr): bool
    {
        if ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $base_type = $statements_analyzer->node_data->getType($expr->var);

            if ($base_type === null
                || !array_all(
                    $base_type->getAtomicTypes(),
                    static fn(Atomic $atomic): bool => $atomic instanceof TArray || $atomic instanceof TKeyedArray,
                )
            ) {
                return false;
            }
        } elseif (!$expr instanceof PhpParser\Node\Expr\PropertyFetch
            && !$expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            return false;
        }

        return self::callsKeepMemoizedResults($expr) !== false
            && ExpressionIdentifier::getExtendedVarId(
                $expr,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            ) !== null;
    }

    /**
     * Whether every method call in a chain of properties and items, once analysed, keeps the memoized results of its
     * receiver, or null if there is none. With `memoizeMethodCallResults`, a chain has an id even if a call in it
     * may change the object. Reading such a chain twice calls it twice, and the second call forgets what the first
     * narrowed.
     */
    private static function callsKeepMemoizedResults(PhpParser\Node\Expr $expr): ?bool
    {
        $memoizable = null;

        while ($expr instanceof PhpParser\Node\Expr\PropertyFetch
            || $expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $expr instanceof PhpParser\Node\Expr\MethodCall
        ) {
            $part = $expr instanceof PhpParser\Node\Expr\MethodCall
                ? $expr->getAttribute(MethodCallPurityAnalyzer::KEEPS_MEMOIZED_RESULTS, false) === true
                : ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch
                    && $expr->dim instanceof PhpParser\Node\Expr\PropertyFetch
                    ? self::callsKeepMemoizedResults($expr->dim)
                    : null);

            if ($part !== null) {
                $memoizable = ($memoizable ?? true) && $part;
            }

            $expr = $expr->var;
        }

        return $memoizable;
    }

    /**
     * Analyzes a call that a nullsafe operator before it in the chain can short-circuit (`$a?->b->c($a->d)`): PHP
     * skips the whole chain, the arguments of the call included, when the receiver of the nullsafe operator is null,
     * so the chain is analyzed as `$a === null ? null : $a->b->c($a->d)`. Only a receiver that is a variable or a
     * property, which reading twice doesn't change, is handled. Returns null when the call is no such chain.
     *
     * @param PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\NullsafeMethodCall $stmt
     */
    public static function analyzeShortCircuitedCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): ?bool {
        if ($stmt->isFirstClassCallable() || !$stmt->getArgs()) {
            return null;
        }

        // the nullsafe operator closest to the start of the chain
        $nullsafe = null;

        $link = $stmt->var;

        while ($link instanceof PhpParser\Node\Expr\MethodCall
            || $link instanceof PhpParser\Node\Expr\PropertyFetch
            || $link instanceof PhpParser\Node\Expr\NullsafeMethodCall
            || $link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $link instanceof PhpParser\Node\Expr\ArrayDimFetch
        ) {
            if ($link instanceof PhpParser\Node\Expr\NullsafeMethodCall
                || $link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            ) {
                $nullsafe = $link;
            }

            $link = $link->var;
        }

        if ($nullsafe === null) {
            return null;
        }

        $receiver_id = ExpressionIdentifier::getExtendedVarId(
            $nullsafe->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($receiver_id === null) {
            return null;
        }

        $receiver_type = $context->vars_in_scope[$receiver_id] ?? null;

        // a property not read yet is analysed to get its type, and a call to know whether it is memoizable
        if (($receiver_type === null || self::callsKeepMemoizedResults($nullsafe->var) !== null)
            && !$nullsafe->var instanceof PhpParser\Node\Expr\Variable
        ) {
            $was_inside_general_use = $context->inside_general_use;

            $context->inside_general_use = true;
            ExpressionAnalyzer::analyze($statements_analyzer, $nullsafe->var, $context);
            $context->inside_general_use = $was_inside_general_use;

            $receiver_type ??= $statements_analyzer->node_data->getType($nullsafe->var);
        }

        $receiver = $nullsafe->var;

        // a call that may change the object runs once: the chain reads what it left from a temporary variable, and
        // the arguments of the later call still run only where it is not null
        if (self::callsKeepMemoizedResults($nullsafe->var) === false) {
            $receiver_type = $statements_analyzer->node_data->getType($nullsafe->var);

            if ($receiver_type?->isNullable()) {
                $tmp_name = '__tmp_nullsafe__' . (int) $nullsafe->var->getAttribute('startFilePos');
                $context->vars_in_scope['$' . $tmp_name] = $receiver_type;
                $receiver = new VirtualVariable($tmp_name, $nullsafe->var->getAttributes());
            }
        }

        if (!$receiver_type?->isNullable()) {
            return null;
        }

        $ternary = new VirtualTernary(
            new VirtualIdentical(
                $receiver,
                new VirtualConstFetch(new VirtualName('null'), $nullsafe->var->getAttributes()),
                $nullsafe->var->getAttributes(),
            ),
            new VirtualConstFetch(new VirtualName('null'), $nullsafe->var->getAttributes()),
            self::replaceLink($stmt, $nullsafe, $receiver),
            $stmt->getAttributes(),
        );

        if (!ExpressionAnalyzer::analyze($statements_analyzer, $ternary, $context)) {
            return false;
        }

        $statements_analyzer->node_data->setType(
            $stmt,
            $statements_analyzer->node_data->getType($ternary) ?? Type::getMixed(),
        );

        // the call is null when the receiver is, and otherwise as the chain without the nullsafe operator is, whose
        // own later `?->` short-circuits the whole chain as well
        $chain_state = NullsafeChainState::of($ternary->else);

        if ($chain_state === NullsafeChainState::None) {
            $chain_state = NullsafeChainState::ShortCircuit->afterLink(
                $statements_analyzer->node_data->getType($ternary->else),
            );
        }

        $chain_state->markOn($stmt);

        return true;
    }

    /**
     * The chain with the nullsafe operator replaced by a plain one on the given receiver
     *
     * @param PhpParser\Node\Expr\NullsafeMethodCall|PhpParser\Node\Expr\NullsafePropertyFetch $nullsafe
     */
    private static function replaceLink(
        PhpParser\Node\Expr $link,
        PhpParser\Node\Expr $nullsafe,
        PhpParser\Node\Expr $receiver,
    ): PhpParser\Node\Expr {
        if ($link === $nullsafe) {
            return $nullsafe instanceof PhpParser\Node\Expr\NullsafeMethodCall
                ? new VirtualMethodCall($receiver, $nullsafe->name, $nullsafe->args, $nullsafe->getAttributes())
                : new VirtualPropertyFetch($receiver, $nullsafe->name, $nullsafe->getAttributes());
        }

        $new_link = clone $link;

        if ($new_link instanceof PhpParser\Node\Expr\MethodCall
            || $new_link instanceof PhpParser\Node\Expr\PropertyFetch
            || $new_link instanceof PhpParser\Node\Expr\NullsafeMethodCall
            || $new_link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $new_link instanceof PhpParser\Node\Expr\ArrayDimFetch
        ) {
            $new_link->var = self::replaceLink($new_link->var, $nullsafe, $receiver);
        }

        return $new_link;
    }

    /**
     * Marks the nullsafe fetches that isset(), empty() and `??` read in isset mode: the links of the chain of fetches
     * above its root, which is read as anywhere else (`($a = $b?->c)->d ?? 1` needs the `?->`). Where an offset or a
     * property name above a link is computed, the `?->` stays needed: it skips their evaluation for a null receiver.
     */
    public static function markIssetChain(PhpParser\Node\Expr $expr): void
    {
        $skipped_is_pure = true;

        while ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $expr instanceof PhpParser\Node\Expr\PropertyFetch
            || $expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch
        ) {
            if ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                $skipped_is_pure = $skipped_is_pure && self::isPureOperand($expr->dim);
            } else {
                $skipped_is_pure = $skipped_is_pure && $expr->name instanceof PhpParser\Node\Identifier;
            }

            if ($expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch && $skipped_is_pure) {
                $expr->setAttribute(self::ISSET_CHAIN_ATTRIBUTE, true);
            }

            $expr = $expr->var;
        }
    }

    /**
     * @psalm-mutation-free
     */
    private static function isPureOperand(?PhpParser\Node $operand): bool
    {
        return $operand === null
            || ($operand instanceof PhpParser\Node\Scalar
                && !$operand instanceof PhpParser\Node\Scalar\InterpolatedString)
            || ($operand instanceof PhpParser\Node\Expr\Variable && is_string($operand->name))
            || $operand instanceof PhpParser\Node\Expr\ConstFetch
            || $operand instanceof PhpParser\Node\Expr\ClassConstFetch;
    }

    /**
     * @param PhpParser\Node\Expr\NullsafePropertyFetch|PhpParser\Node\Expr\NullsafeMethodCall $stmt
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): bool {
        $receiver_id = $stmt->var instanceof PhpParser\Node\Expr\PropertyFetch
            ? ExpressionIdentifier::getExtendedVarId(
                $stmt->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            )
            : null;

        $var_type = $receiver_id !== null ? $context->vars_in_scope[$receiver_id] ?? null : null;

        // a receiver the context has no type for (a call, or a property not read yet) is analysed to get its type
        // (a call also, to know whether it is memoizable)
        if (($var_type === null || self::callsKeepMemoizedResults($stmt->var) !== null)
            && !$stmt->var instanceof PhpParser\Node\Expr\Variable
        ) {
            $was_inside_general_use = $context->inside_general_use;

            $context->inside_general_use = true;
            ExpressionAnalyzer::analyze($statements_analyzer, $stmt->var, $context);
            $context->inside_general_use = $was_inside_general_use;

            $var_type ??= $statements_analyzer->node_data->getType($stmt->var);
        }

        // what the call left of the receiver, not what was known before it
        if (self::callsKeepMemoizedResults($stmt->var) === false) {
            $receiver_id = null;
            $var_type = $statements_analyzer->node_data->getType($stmt->var);
        }

        if ($receiver_id !== null) {
            // a chain of variables and properties is analysed as it stands, so that what is known of it applies
            $tmp_var = $stmt->var;
        } elseif (!$stmt->var instanceof PhpParser\Node\Expr\Variable) {
            // a property, static property or array item is the one the call acts on: what the call does to the
            // object (what it stores in it, for the taint analysis) would be lost on a temporary variable
            if ($var_type
                && !self::isStoredInPlace($statements_analyzer, $stmt->var)
            ) {
                $tmp_name = '__tmp_nullsafe__' . (int) $stmt->var->getAttribute('startFilePos');

                $context->vars_in_scope['$' . $tmp_name] = $var_type;

                $tmp_var = new VirtualVariable($tmp_name, $stmt->var->getAttributes());
            } else {
                $tmp_var = $stmt->var;
            }
        } else {
            $tmp_var = $stmt->var;
            $var_type = is_string($stmt->var->name) ? $context->vars_in_scope['$' . $stmt->var->name] ?? null : null;
        }

        $null_value1 = new VirtualConstFetch(
            new VirtualName('null'),
            $stmt->var->getAttributes(),
        );

        $null_comparison = new VirtualIdentical(
            $tmp_var,
            $null_value1,
            $stmt->var->getAttributes(),
        );

        $null_value2 = new VirtualConstFetch(
            new VirtualName('null'),
            $stmt->var->getAttributes(),
        );

        if ($stmt instanceof PhpParser\Node\Expr\NullsafePropertyFetch) {
            $ternary = new VirtualTernary(
                $null_comparison,
                $null_value2,
                new VirtualPropertyFetch($tmp_var, $stmt->name, $stmt->getAttributes()),
                $stmt->getAttributes(),
            );
        } else {
            $method_call = new VirtualMethodCall($tmp_var, $stmt->name, $stmt->args, $stmt->getAttributes());

            $ternary = new VirtualTernary(
                $null_comparison,
                $null_value2,
                $method_call,
                $stmt->getAttributes(),
            );
        }

        $receiver_is_known = $stmt instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            && $receiver_id !== null
            && $var_type !== null
            && $var_type->isObjectType()
            && !$var_type->isNullable()
            && !$var_type->possibly_undefined
            && !$var_type->possibly_undefined_from_try;

        // checking a known receiver against null is reported, but must not make the context forget what it knows
        // of the receiver's properties
        ExpressionAnalyzer::analyze($statements_analyzer, $ternary, $receiver_is_known ? clone $context : $context);

        $ternary_type = $statements_analyzer->node_data->getType($ternary);

        $call_type = $statements_analyzer->node_data->getType($ternary->else);

        if ($receiver_is_known) {
            $fetch = new VirtualPropertyFetch($tmp_var, $stmt->name, $stmt->getAttributes());

            ExpressionAnalyzer::analyze($statements_analyzer, $fetch, $context);

            $call_type = $statements_analyzer->node_data->getType($fetch);
        }

        // what the method asserts when it returns true holds where the nullsafe call is truthy (not where it is falsy:
        // the receiver may be null)
        $if_true_assertions = isset($method_call)
            ? $statements_analyzer->node_data->getIfTrueAssertions($method_call)
            : null;

        // a receiver analysed as it stands was read again where it is not null, which is not its type for the chain
        if ($tmp_var === $stmt->var && $var_type !== null) {
            $statements_analyzer->node_data->setType($stmt->var, $var_type);
        }

        if ($stmt instanceof PhpParser\Node\Expr\NullsafeMethodCall
            && $if_true_assertions !== null
            && $if_true_assertions !== []
        ) {
            $statements_analyzer->node_data->setIfTrueAssertions($stmt, $if_true_assertions);
        }

        // a non-null receiver never short-circuits: the null branch is dead
        if ($call_type
            && $var_type
            && $var_type->isObjectType()
            && !$var_type->isNullable()
            && !$var_type->possibly_undefined
            && !$var_type->possibly_undefined_from_try
        ) {
            NullsafeChainState::None->markOn($stmt);
            $statements_analyzer->node_data->setType($stmt, $call_type);

            return true;
        }

        // isset(), empty() and `??` give null for a null receiver, with or without the nullsafe operator
        if ($stmt instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            && $context->inside_isset
            && $stmt->getAttribute(self::ISSET_CHAIN_ATTRIBUTE) === true
        ) {
            $issue = new RedundantNullsafeOperator(
                'The nullsafe operator is redundant: isset(), empty() and ?? already give null for a null receiver',
                new CodeLocation($statements_analyzer->getSource(), $stmt),
            );
            // the links of a chain start at the same place
            $issue->dupe_key = (string) $stmt->getEndFilePos();

            IssueBuffer::maybeAdd($issue, $statements_analyzer->getSuppressedIssues());
        }

        // the null branch is the short-circuit, so any null the call/fetch on the non-null receiver adds is a real one
        $chain_state = NullsafeChainState::None;

        if ($ternary_type && $ternary_type->isNullable()) {
            $chain_state = NullsafeChainState::ShortCircuit->afterLink($call_type);
        }

        $chain_state->markOn($stmt);

        $statements_analyzer->node_data->setType($stmt, $ternary_type ?? Type::getMixed());

        return true;
    }
}
