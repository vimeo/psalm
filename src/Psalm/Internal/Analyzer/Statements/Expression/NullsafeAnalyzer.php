<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Issue\RedundantNullsafeOperator;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualIdentical;
use Psalm\Node\Expr\PartialApplication;
use Psalm\Node\Expr\VirtualBooleanNot;
use Psalm\Node\Expr\VirtualConstFetch;
use Psalm\Node\Expr\VirtualIsset;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualPropertyFetch;
use Psalm\Node\Expr\VirtualTernary;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\VirtualName;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;

use function array_all;
use function is_string;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * @internal
 */
final class NullsafeAnalyzer
{
    private const ISSET_CHAIN_ATTRIBUTE = 'issetChain';

    private const TEMPORARY_VAR_PREFIX = '$__tmp_nullsafe__';

    /**
     * The receivers that are evaluated into a temporary variable, by file and offset: the variable is
     * `$__tmp_nullsafe__` followed by the offset, issue messages show the code of the receiver instead
     *
     * @var array<string, array<int, PhpParser\Node\Expr>>
     */
    private static array $receivers = [];

    /**
     * The id of a variable as issue messages show it: the temporary variable of a receiver is shown as the code of
     * the receiver
     *
     * @return ($var_id is null ? null : string)
     */
    public static function getDisplayName(?string $var_id, string $file_path): ?string
    {
        if ($var_id === null || !str_starts_with($var_id, self::TEMPORARY_VAR_PREFIX)) {
            return $var_id;
        }

        $offset = (int) substr($var_id, strlen(self::TEMPORARY_VAR_PREFIX));
        $receiver = self::$receivers[$file_path][$offset] ?? null;
        // a property or an item of the receiver
        $suffix = substr($var_id, strlen(self::TEMPORARY_VAR_PREFIX . $offset));

        if ($receiver === null || ($suffix !== '' && $suffix[0] !== '-' && $suffix[0] !== '[')) {
            return $var_id;
        }

        $receiver_name = ExpressionIdentifier::getNameForMessage(null, $receiver);

        // what follows the receiver must not bind to its last operand only
        if ($receiver instanceof PhpParser\Node\Expr\New_
            || (!$receiver instanceof PhpParser\Node\Expr\Variable
                && !$receiver instanceof PhpParser\Node\Expr\CallLike
                && !$receiver instanceof PartialApplication
                && !$receiver instanceof PhpParser\Node\Expr\PropertyFetch
                && !$receiver instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                && !$receiver instanceof PhpParser\Node\Expr\StaticPropertyFetch
                && !$receiver instanceof PhpParser\Node\Expr\ArrayDimFetch
                && !$receiver instanceof PhpParser\Node\Expr\ConstFetch
                && !$receiver instanceof PhpParser\Node\Expr\ClassConstFetch)
        ) {
            $receiver_name = '(' . $receiver_name . ')';
        }

        return $receiver_name . $suffix;
    }

    /**
     * Forgets the receivers of the files analysed so far, whose statements are not kept
     */
    public static function clearReceivers(): void
    {
        self::$receivers = [];
    }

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

        return ExpressionIdentifier::getExtendedVarId(
            $expr,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        ) !== null;
    }

    /**
     * Whether the array always has the item: the key, or each of the keys, is one that the shape requires
     *
     * @psalm-capabilities read-props
     */
    private static function isAlwaysSet(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $expr,
    ): bool {
        $array_type = $statements_analyzer->node_data->getType($expr->var);
        $dim_type = $expr->dim ? $statements_analyzer->node_data->getType($expr->dim) : null;

        if ($array_type === null
            || $dim_type === null
            || $array_type->possibly_undefined
            || $array_type->possibly_undefined_from_try
            || !$array_type->isSingleAtomic()
        ) {
            return false;
        }

        $array = $array_type->getSingleAtomic();

        if (!$array instanceof TKeyedArray) {
            return false;
        }

        foreach ($dim_type->getAtomicTypes() as $key) {
            if (!$key instanceof TLiteralString && !$key instanceof TLiteralInt) {
                return false;
            }

            $value = $array->properties[$key->value] ?? null;

            if ($value === null || $value->possibly_undefined) {
                return false;
            }
        }

        return true;
    }

    /**
     * The method calls that a chain of properties and items runs, in its offsets too. With `memoizeMethodCallResults`
     * (or for a call that is memoizable anyway) such a chain has an id, so it is analysed as it stands, which reads it
     * twice. PHP runs its calls once: their second analysis keeps what the first gave instead of forgetting, after a
     * call that may change the object, what the first narrowed.
     *
     * @psalm-capabilities read-props
     * @return list<PhpParser\Node\Expr\MethodCall>
     */
    private static function getCallsOfChain(PhpParser\Node\Expr $expr): array
    {
        $calls = [];

        while ($expr instanceof PhpParser\Node\Expr\PropertyFetch
            || $expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $expr instanceof PhpParser\Node\Expr\MethodCall
        ) {
            if ($expr instanceof PhpParser\Node\Expr\MethodCall) {
                $calls[] = $expr;
            } elseif ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch && $expr->dim !== null) {
                $calls = [...$calls, ...self::getCallsOfChain($expr->dim)];
            }

            $expr = $expr->var;
        }

        return $calls;
    }

    /**
     * Analyzes a call that a nullsafe operator before it in the chain can short-circuit (`$a?->b->c($a->d)`): PHP
     * skips the whole chain, the arguments of the call included, when the receiver of the nullsafe operator is null,
     * so the chain is analyzed as `$a === null ? null : $a->b->c($a->d)`. Only a receiver that is a variable or a
     * chain of properties, which reading twice doesn't change once its calls are analysed once, is handled. Returns
     * null when the call is no such chain.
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

        $calls = self::getCallsOfChain($nullsafe->var);

        // a property not read yet is analysed to get its type, and a chain that runs a call to get what the call leaves
        if (($receiver_type === null || $calls !== [])
            && !$nullsafe->var instanceof PhpParser\Node\Expr\Variable
        ) {
            $was_inside_general_use = $context->inside_general_use;

            $context->inside_general_use = true;
            ExpressionAnalyzer::analyze($statements_analyzer, $nullsafe->var, $context);
            $context->inside_general_use = $was_inside_general_use;

            $receiver_type = $statements_analyzer->node_data->getType($nullsafe->var);
        }

        if (!$receiver_type?->isNullable()) {
            return null;
        }

        $ternary = new VirtualTernary(
            new VirtualIdentical(
                $nullsafe->var,
                new VirtualConstFetch(new VirtualName('null'), $nullsafe->var->getAttributes()),
                $nullsafe->var->getAttributes(),
            ),
            new VirtualConstFetch(new VirtualName('null'), $nullsafe->var->getAttributes()),
            self::replaceLink($stmt, $nullsafe),
            $stmt->getAttributes(),
        );

        $statements_analyzer->node_data->markEvaluated($calls);

        try {
            if (!ExpressionAnalyzer::analyze($statements_analyzer, $ternary, $context)) {
                return false;
            }
        } finally {
            $statements_analyzer->node_data->unmarkEvaluated($calls);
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
     * The chain with the nullsafe operator replaced by a plain one
     *
     * @param PhpParser\Node\Expr\NullsafeMethodCall|PhpParser\Node\Expr\NullsafePropertyFetch $nullsafe
     */
    private static function replaceLink(PhpParser\Node\Expr $link, PhpParser\Node\Expr $nullsafe): PhpParser\Node\Expr
    {
        if ($link === $nullsafe) {
            return $nullsafe instanceof PhpParser\Node\Expr\NullsafeMethodCall
                ? new VirtualMethodCall($nullsafe->var, $nullsafe->name, $nullsafe->args, $nullsafe->getAttributes())
                : new VirtualPropertyFetch($nullsafe->var, $nullsafe->name, $nullsafe->getAttributes());
        }

        $new_link = clone $link;

        if ($new_link instanceof PhpParser\Node\Expr\MethodCall
            || $new_link instanceof PhpParser\Node\Expr\PropertyFetch
            || $new_link instanceof PhpParser\Node\Expr\NullsafeMethodCall
            || $new_link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $new_link instanceof PhpParser\Node\Expr\ArrayDimFetch
        ) {
            $new_link->var = self::replaceLink($new_link->var, $nullsafe);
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

        $calls = self::getCallsOfChain($stmt->var);

        // a receiver the context has no type for (a call, or a property not read yet) is analysed to get its type, and
        // a chain that runs a call to get what the call leaves
        if (($var_type === null || $calls !== []) && !$stmt->var instanceof PhpParser\Node\Expr\Variable) {
            $was_inside_general_use = $context->inside_general_use;

            $context->inside_general_use = true;
            ExpressionAnalyzer::analyze($statements_analyzer, $stmt->var, $context);
            $context->inside_general_use = $was_inside_general_use;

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
                // the offset makes it unique; issue messages show the code of the receiver
                // ({@see self::getDisplayName()})
                $receiver_offset = (int) $stmt->var->getAttribute('startFilePos');
                $tmp_var_id = self::TEMPORARY_VAR_PREFIX . $receiver_offset;
                self::$receivers[$statements_analyzer->getFilePath()][$receiver_offset] = $stmt->var;

                $context->vars_in_scope[$tmp_var_id] = $var_type;

                $tmp_var = new VirtualVariable(substr($tmp_var_id, 1), $stmt->var->getAttributes());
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

        // isset(), empty() and `??` read a missing array item as null, which the item's own type doesn't include, so
        // the receiver is checked with isset() instead of against null
        $null_comparison = $context->inside_isset
            && $tmp_var === $stmt->var
            && $stmt->var instanceof PhpParser\Node\Expr\ArrayDimFetch
            && !self::isAlwaysSet($statements_analyzer, $stmt->var)
            ? new VirtualBooleanNot(
                new VirtualIsset([$tmp_var], $stmt->var->getAttributes()),
                $stmt->var->getAttributes(),
            )
            : new VirtualIdentical(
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
        $statements_analyzer->node_data->markEvaluated($calls);

        try {
            ExpressionAnalyzer::analyze(
                $statements_analyzer,
                $ternary,
                $receiver_is_known ? clone $context : $context,
            );

            $ternary_type = $statements_analyzer->node_data->getType($ternary);

            $call_type = $statements_analyzer->node_data->getType($ternary->else);

            if ($receiver_is_known) {
                $fetch = new VirtualPropertyFetch($tmp_var, $stmt->name, $stmt->getAttributes());

                ExpressionAnalyzer::analyze($statements_analyzer, $fetch, $context);

                $call_type = $statements_analyzer->node_data->getType($fetch);
            }
        } finally {
            $statements_analyzer->node_data->unmarkEvaluated($calls);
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
