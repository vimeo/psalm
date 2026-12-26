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
use Psalm\Type\Union;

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
     * temporary variable. A property read from a memoizable call only has an id once it is analysed.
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
     * The type of the receiver, null for a variable the context doesn't know. A receiver the context has no type for (a
     * call, or a property not read yet) is analysed to get its type, and a chain that runs a call to get what the call
     * leaves.
     *
     * @param ?string $receiver_id the id under which the context may know the receiver
     * @param list<PhpParser\Node\Expr\MethodCall> $calls the calls that the receiver runs
     */
    private static function getReceiverType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $receiver,
        ?string $receiver_id,
        array $calls,
        Context $context,
    ): ?Union {
        $type = $receiver_id !== null && $calls === [] ? $context->vars_in_scope[$receiver_id] ?? null : null;

        if ($type !== null || $receiver instanceof PhpParser\Node\Expr\Variable) {
            return $type;
        }

        $was_inside_general_use = $context->inside_general_use;

        $context->inside_general_use = true;
        ExpressionAnalyzer::analyze($statements_analyzer, $receiver, $context);
        $context->inside_general_use = $was_inside_general_use;

        return $statements_analyzer->node_data->getType($receiver);
    }

    /**
     * What a link of a chain is read from: `$a->b` for `$a->b->c`, `$a->b['c']` and `$a->b::c()`
     *
     * @psalm-capabilities read-props
     */
    private static function getReceiverOfLink(PhpParser\Node\Expr $link): ?PhpParser\Node\Expr
    {
        if ($link instanceof PhpParser\Node\Expr\MethodCall
            || $link instanceof PhpParser\Node\Expr\PropertyFetch
            || $link instanceof PhpParser\Node\Expr\NullsafeMethodCall
            || $link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $link instanceof PhpParser\Node\Expr\ArrayDimFetch
        ) {
            return $link->var;
        }

        return ($link instanceof PhpParser\Node\Expr\StaticCall
                || $link instanceof PhpParser\Node\Expr\StaticPropertyFetch)
            && $link->class instanceof PhpParser\Node\Expr
                ? $link->class
                : null;
    }

    /**
     * Whether the link evaluates more than its receiver: arguments, or an offset or a name that is computed
     *
     * @psalm-capabilities read-props
     */
    private static function evaluatesOperand(PhpParser\Node\Expr $link): bool
    {
        if ($link instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            return !self::isPureOperand($link->dim);
        }

        if ($link instanceof PhpParser\Node\Expr\MethodCall
            || $link instanceof PhpParser\Node\Expr\NullsafeMethodCall
            || $link instanceof PhpParser\Node\Expr\StaticCall
        ) {
            if ($link->isFirstClassCallable()) {
                return false;
            }

            if ($link->getArgs() !== []) {
                return true;
            }
        } elseif (!$link instanceof PhpParser\Node\Expr\PropertyFetch
            && !$link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            && !$link instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            return false;
        }

        return $link->name instanceof PhpParser\Node\Expr && !self::isPureOperand($link->name);
    }

    /**
     * Analyzes a link of a chain that a nullsafe operator before it can short-circuit (`$a?->b->c($a->d)`,
     * `$a?->b[$a->d]`): PHP skips the whole chain, the arguments, offsets and names it computes included, when the
     * receiver of the nullsafe operator is null, so the chain is analyzed as `$a === null ? null : $a->b->c($a->d)`.
     * Only a receiver that is a variable or a chain of properties, which reading twice doesn't change once its calls
     * are analysed once, is handled, not one that writes a variable (`($a = f())?->b[g()]`). Returns null when the
     * link is in no such chain, or evaluates its receiver only.
     */
    public static function analyzeShortCircuitedLink(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): ?bool {
        if (!self::evaluatesOperand($stmt)) {
            return null;
        }

        // the nullsafe operator closest to the start of the chain
        $nullsafe = null;

        $link = self::getReceiverOfLink($stmt);

        while ($link !== null) {
            if ($link instanceof PhpParser\Node\Expr\NullsafeMethodCall
                || $link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            ) {
                $nullsafe = $link;
            }

            $link = self::getReceiverOfLink($link);
        }

        if ($nullsafe === null) {
            return null;
        }

        if ($statements_analyzer->codebase->analyzer->type_report !== null) {
            // an earlier pass may have analysed the links on a copy, and this one analyse them
            for ($link = $stmt; $link !== null && $link !== $nullsafe;) {
                $link = self::getReceiverOfLink($link);

                if ($link !== null) {
                    $statements_analyzer->node_data->forgetReportedType($link);
                }
            }
        }

        $receiver_id = ExpressionIdentifier::getExtendedVarId(
            $nullsafe->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($receiver_id === null
            || (new PhpParser\NodeFinder())->findFirst($nullsafe->var, ExpressionIdentifier::isVarWrite(...)) !== null
        ) {
            return null;
        }

        $calls = self::getCallsOfChain($nullsafe->var);

        $receiver_type = self::getReceiverType($statements_analyzer, $nullsafe->var, $receiver_id, $calls, $context);

        if (!$receiver_type?->isNullable()) {
            return null;
        }

        $evaluated = $calls;
        $plain_receiver = $nullsafe->var;

        if ($plain_receiver instanceof PhpParser\Node\Expr\MethodCall && !$receiver_type->isNull()) {
            // the call isn't analysed again where the receiver is not null, so its type there is given
            $plain_receiver = clone $plain_receiver;
            $not_null_type = $receiver_type->getBuilder();
            $not_null_type->removeType('null');
            $statements_analyzer->node_data->setType($plain_receiver, $not_null_type->freeze());
            $evaluated[] = $plain_receiver;
        }

        $ternary = new VirtualTernary(
            self::getNullCheck($statements_analyzer, $nullsafe->var, $nullsafe->var, $context),
            new VirtualConstFetch(new VirtualName('null'), $nullsafe->var->getAttributes()),
            self::replaceLink($stmt, $nullsafe, self::getPlainLink($nullsafe, $plain_receiver)),
            $stmt->getAttributes(),
        );

        $statements_analyzer->node_data->markEvaluated($evaluated);

        try {
            if (!ExpressionAnalyzer::analyze($statements_analyzer, $ternary, $context)) {
                return false;
            }
        } finally {
            $statements_analyzer->node_data->unmarkEvaluated($evaluated);
        }

        // the receiver was read again where it is not null, which is not its type for the chain
        $statements_analyzer->node_data->setType($nullsafe->var, $receiver_type);

        $statements_analyzer->node_data->setType(
            $stmt,
            $statements_analyzer->node_data->getType($ternary) ?? Type::getMixed(),
        );

        if ($statements_analyzer->codebase->analyzer->type_report !== null) {
            self::reportTypesOfLinks($statements_analyzer, $stmt, $ternary->else, $nullsafe, $receiver_type);
        }

        if ($stmt instanceof PhpParser\Node\Expr\StaticCall) {
            self::copyIfTrueAssertions($statements_analyzer, $ternary->else, $stmt);
        }

        // the link is null when the receiver is, and otherwise as the chain without the nullsafe operator is, whose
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
     * Records the types of the links between the nullsafe operator and $stmt for the type report: only their copies,
     * read from a receiver that is not null, are analysed
     */
    private static function reportTypesOfLinks(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        PhpParser\Node\Expr $copy,
        PhpParser\Node\Expr $nullsafe,
        Union $receiver_type,
    ): void {
        $node_data = $statements_analyzer->node_data;

        for ($link = $stmt; $link !== $nullsafe;) {
            $link = self::getReceiverOfLink($link);
            $copy = self::getReceiverOfLink($copy);

            if ($link === null || $copy === null) {
                return;
            }

            $type = $node_data->getReportedType($copy) ?? $node_data->getType($copy);

            if ($receiver_type->isNull()) {
                $node_data->setReportedType($link, Type::getNull());
            } elseif ($type !== null) {
                $node_data->setReportedType(
                    $link,
                    Type::combineUnionTypes($type, Type::getNull(), $statements_analyzer->codebase),
                );
            }
        }
    }

    /**
     * What a method asserts when it returns true holds where the call that can be short-circuited is truthy (not where
     * it is falsy: the receiver may be null)
     */
    private static function copyIfTrueAssertions(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $analyzed_call,
        PhpParser\Node\Expr\NullsafeMethodCall|PhpParser\Node\Expr\StaticCall $stmt,
    ): void {
        $if_true_assertions = $analyzed_call instanceof PhpParser\Node\Expr\CallLike
            ? $statements_analyzer->node_data->getIfTrueAssertions($analyzed_call) ?? []
            : [];

        if ($if_true_assertions !== []) {
            $statements_analyzer->node_data->setIfTrueAssertions($stmt, $if_true_assertions);
        }
    }

    /**
     * The call or the fetch of the nullsafe operator, made on the receiver without checking it
     */
    private static function getPlainLink(
        PhpParser\Node\Expr\NullsafeMethodCall|PhpParser\Node\Expr\NullsafePropertyFetch $nullsafe,
        PhpParser\Node\Expr $receiver,
    ): VirtualMethodCall|VirtualPropertyFetch {
        return $nullsafe instanceof PhpParser\Node\Expr\NullsafeMethodCall
            ? new VirtualMethodCall($receiver, $nullsafe->name, $nullsafe->args, $nullsafe->getAttributes())
            : new VirtualPropertyFetch($receiver, $nullsafe->name, $nullsafe->getAttributes());
    }

    /**
     * The chain with the plain link in place of the one of the nullsafe operator
     *
     * @psalm-pure
     */
    private static function replaceLink(
        PhpParser\Node\Expr $link,
        PhpParser\Node\Expr $nullsafe,
        PhpParser\Node\Expr $plain_link,
    ): PhpParser\Node\Expr {
        if ($link === $nullsafe) {
            return $plain_link;
        }

        $new_link = clone $link;

        if ($new_link instanceof PhpParser\Node\Expr\MethodCall
            || $new_link instanceof PhpParser\Node\Expr\PropertyFetch
            || $new_link instanceof PhpParser\Node\Expr\NullsafeMethodCall
            || $new_link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $new_link instanceof PhpParser\Node\Expr\ArrayDimFetch
        ) {
            $new_link->var = self::replaceLink($new_link->var, $nullsafe, $plain_link);
        } elseif (($new_link instanceof PhpParser\Node\Expr\StaticCall
                || $new_link instanceof PhpParser\Node\Expr\StaticPropertyFetch)
            && $new_link->class instanceof PhpParser\Node\Expr
        ) {
            $new_link->class = self::replaceLink($new_link->class, $nullsafe, $plain_link);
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
        while ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $expr instanceof PhpParser\Node\Expr\PropertyFetch
            || $expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch
        ) {
            $skipped_is_pure = $expr instanceof PhpParser\Node\Expr\ArrayDimFetch
                ? self::isPureOperand($expr->dim)
                : $expr->name instanceof PhpParser\Node\Identifier;

            if (!$skipped_is_pure) {
                return;
            }

            if ($expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch) {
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
     * Gives the type of the receiver to a temporary variable, whose offset makes it unique. Issue messages show the
     * code of the receiver ({@see self::getDisplayName()}).
     */
    private static function storeInTemporaryVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $receiver,
        Union $receiver_type,
        Context $context,
    ): VirtualVariable {
        $offset = (int) $receiver->getAttribute('startFilePos');
        $var_id = self::TEMPORARY_VAR_PREFIX . $offset;

        self::$receivers[$statements_analyzer->getFilePath()][$offset] = $receiver;
        $context->vars_in_scope[$var_id] = $receiver_type;

        return new VirtualVariable(substr($var_id, 1), $receiver->getAttributes());
    }

    /**
     * The condition under which the nullsafe operator short-circuits
     *
     * @param PhpParser\Node\Expr $read_receiver the receiver, or the temporary variable it is stored in
     */
    private static function getNullCheck(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $receiver,
        PhpParser\Node\Expr $read_receiver,
        Context $context,
    ): PhpParser\Node\Expr {
        // isset(), empty() and `??` read a missing array item as null, which the item's own type doesn't include, so
        // the receiver is checked with isset() instead of against null
        if ($context->inside_isset
            && $read_receiver === $receiver
            && $receiver instanceof PhpParser\Node\Expr\ArrayDimFetch
            && !self::isAlwaysSet($statements_analyzer, $receiver)
        ) {
            $attributes = $receiver->getAttributes();

            return new VirtualBooleanNot(new VirtualIsset([$receiver], $attributes), $attributes);
        }

        return self::isNull($read_receiver);
    }

    private static function isNull(PhpParser\Node\Expr $expr): VirtualIdentical
    {
        $attributes = $expr->getAttributes();

        return new VirtualIdentical(
            $expr,
            new VirtualConstFetch(new VirtualName('null'), $attributes),
            $attributes,
        );
    }

    /**
     * @param PhpParser\Node\Expr\NullsafePropertyFetch|PhpParser\Node\Expr\NullsafeMethodCall $stmt
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): bool {
        $receiver = $stmt->var;

        $receiver_id = $receiver instanceof PhpParser\Node\Expr\Variable
            || $receiver instanceof PhpParser\Node\Expr\PropertyFetch
                ? ExpressionIdentifier::getExtendedVarId(
                    $receiver,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                )
                : null;

        $calls = self::getCallsOfChain($receiver);

        $receiver_type = self::getReceiverType($statements_analyzer, $receiver, $receiver_id, $calls, $context);

        // A chain of variables and properties is analysed as it stands, so that what is known of it applies. So is a
        // static property or an array item: it is the one the call acts on, and what the call does to the object (what
        // it stores in it, for the taint analysis) would be lost on a temporary variable
        $read_receiver = $receiver_id !== null
            || $receiver_type === null
            || $receiver instanceof PhpParser\Node\Expr\Variable
            || self::isStoredInPlace($statements_analyzer, $receiver)
                ? $receiver
                : self::storeInTemporaryVariable($statements_analyzer, $receiver, $receiver_type, $context);

        $fetch_or_call = self::getPlainLink($stmt, $read_receiver);

        $ternary = new VirtualTernary(
            self::getNullCheck($statements_analyzer, $receiver, $read_receiver, $context),
            new VirtualConstFetch(new VirtualName('null'), $receiver->getAttributes()),
            $fetch_or_call,
            $stmt->getAttributes(),
        );

        $is_never_null = $receiver_type !== null
            && $receiver_type->isObjectType()
            && !$receiver_type->isNullable()
            && !$receiver_type->possibly_undefined
            && !$receiver_type->possibly_undefined_from_try;

        $receiver_is_known = $is_never_null
            && $stmt instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            && $receiver instanceof PhpParser\Node\Expr\PropertyFetch
            && $receiver_id !== null;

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

            if ($receiver_is_known) {
                ExpressionAnalyzer::analyze($statements_analyzer, $fetch_or_call, $context);
            }

            $own_type = $statements_analyzer->node_data->getType($fetch_or_call);
        } finally {
            $statements_analyzer->node_data->unmarkEvaluated($calls);
        }

        // a receiver analysed as it stands was read again where it is not null, which is not its type for the chain
        if ($read_receiver === $receiver && $receiver_type !== null) {
            $statements_analyzer->node_data->setType($receiver, $receiver_type);
        }

        if ($stmt instanceof PhpParser\Node\Expr\NullsafeMethodCall) {
            self::copyIfTrueAssertions($statements_analyzer, $fetch_or_call, $stmt);
        }

        // a non-null receiver never short-circuits: the null branch is dead
        if ($own_type && $is_never_null) {
            NullsafeChainState::None->markOn($stmt);
            $statements_analyzer->node_data->setType($stmt, $own_type);

            return true;
        }

        // isset(), empty() and `??` give null for a null receiver, with or without the nullsafe operator
        if ($stmt instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            && $context->inside_isset
            && $stmt->getAttribute(self::ISSET_CHAIN_ATTRIBUTE) === true
        ) {
            $issue = new RedundantNullsafeOperator(
                'The nullsafe operator is redundant: isset(), empty() and ?? already give null for a null receiver',
                new CodeLocation($statements_analyzer, $stmt),
            );
            // the links of a chain start at the same place
            $issue->dupe_key = (string) $stmt->getEndFilePos();

            IssueBuffer::maybeAdd($issue, $statements_analyzer->getSuppressedIssues());
        }

        // the null branch is the short-circuit, so any null the call/fetch on the non-null receiver adds is a real one
        $chain_state = NullsafeChainState::None;

        if ($ternary_type && $ternary_type->isNullable()) {
            $chain_state = NullsafeChainState::ShortCircuit->afterLink($own_type);
        }

        $chain_state->markOn($stmt);

        $statements_analyzer->node_data->setType($stmt, $ternary_type ?? Type::getMixed());

        return true;
    }
}
