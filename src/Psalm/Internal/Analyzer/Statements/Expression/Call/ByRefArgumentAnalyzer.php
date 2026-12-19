<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;

use function array_key_last;
use function is_string;

/**
 * A callee with the write-refs capability may write through its by-reference parameters:
 * what that costs the caller depends on what the caller passes, not on the callee. Writing a
 * local of the caller is nothing, a by-reference parameter of the caller is write-refs, a
 * property is write-props (write-this-props on `$this`), global state is write-globals.
 *
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class ByRefArgumentAnalyzer
{
    /**
     * The capabilities a call needs, with the callee's write-refs replaced by the cost of the
     * arguments actually passed by reference.
     *
     * @param CapabilitySet $capabilities
     * @param array<int, FunctionLikeParameter>|null $params the callee's parameters, null when unknown
     * @param list<Arg|PhpParser\Node\VariadicPlaceholder> $args
     * @param bool $impure_callee whether the callee is impure; the receiver adjustment can hide that from $capabilities
     * @param CapabilitySet $assumed_capabilities what of $capabilities is assumed, not known (see
     *     GlobalStateAnalyzer::getAssumedGlobalWrite()), with what the arguments are assumed to write
     * @param-out CapabilitySet $assumed_capabilities
     * @return CapabilitySet
     */
    public static function adjustCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        int $capabilities,
        ?array $params,
        array $args,
        bool $impure_callee = false,
        int &$assumed_capabilities = Capabilities::NONE,
    ): int {
        // an impure callee may do anything, writing references it reaches some other way included; the capabilities
        // may already be without what a call of it costs the receiver (see $impure_callee)
        if (($capabilities & Capabilities::WRITE_REFS) === 0
            || $capabilities === Capabilities::ALL
            || $impure_callee
        ) {
            return $capabilities;
        }

        if ($params === null) {
            return $capabilities;
        }

        $capabilities &= ~Capabilities::WRITE_REFS;
        // what the `<capabilityRestrictions>` need to know of the writes
        $restricted = $statements_analyzer->getCodebase()->config->restricted_capabilities !== Capabilities::NONE;
        $assumed_writes = Capabilities::NONE;
        $known_writes = Capabilities::NONE;

        foreach ($args as $index => $arg) {
            if (!$arg instanceof Arg) {
                continue;
            }

            $param = self::getParam($params, $arg, $index);

            if ($param === null || !$param->by_ref) {
                continue;
            }

            $writes = self::getWriteCapabilities($statements_analyzer, $context, $arg->value);
            $capabilities |= $writes;

            if (!$restricted) {
                continue;
            }

            $assumed_write = match (true) {
                // the property is assigned like the argument of AssignmentAnalyzer::assignByRefParam(), which counts
                $arg->value instanceof Expr\PropertyFetch && $arg->value->name instanceof PhpParser\Node\Identifier
                    => $writes,
                ($writes & Capabilities::WRITE_GLOBALS) !== Capabilities::NONE
                    => GlobalStateAnalyzer::getAssumedGlobalWrite($statements_analyzer, $arg->value, $context),
                default => Capabilities::NONE,
            };

            $assumed_writes |= $assumed_write;
            $known_writes |= $writes & ~$assumed_write;
        }

        if ($restricted) {
            $assumed_capabilities = ($assumed_capabilities | $assumed_writes) & ~$known_writes;
        }

        return $capabilities;
    }

    /**
     * The capabilities a call of a callee whose parameters aren't known (a method called by a name
     * Psalm doesn't know) needs, with the callee's write-refs replaced by the cost of the arguments
     * that may be passed by reference: any variable, element or property may, a temporary can't.
     *
     * @param CapabilitySet $capabilities
     * @param list<Arg|PhpParser\Node\VariadicPlaceholder> $args
     * @return CapabilitySet
     */
    public static function adjustUnknownParamsCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        int $capabilities,
        array $args,
    ): int {
        if (($capabilities & Capabilities::WRITE_REFS) === 0 || $capabilities === Capabilities::ALL) {
            return $capabilities;
        }

        $capabilities &= ~Capabilities::WRITE_REFS;

        foreach ($args as $arg) {
            if (!$arg instanceof Arg) {
                continue;
            }

            $root = $arg->value;

            while ($root instanceof Expr\ArrayDimFetch) {
                $root = $root->var;
            }

            if ($root instanceof Expr\Variable
                || $root instanceof Expr\PropertyFetch
                || $root instanceof Expr\StaticPropertyFetch
            ) {
                $capabilities |= self::getWriteCapabilities($statements_analyzer, $context, $arg->value);
            }
        }

        return $capabilities;
    }

    /**
     * @param array<int, FunctionLikeParameter> $params
     * @psalm-mutation-free
     */
    public static function getParam(array $params, Arg $arg, int $index): ?FunctionLikeParameter
    {
        if ($arg->name !== null) {
            $name = $arg->name->toString();

            foreach ($params as $param) {
                if ($param->name === $name) {
                    return $param;
                }
            }

            return null;
        }

        if (isset($params[$index])) {
            return $params[$index];
        }

        if ($params === []) {
            return null;
        }

        $last = $params[array_key_last($params)];

        return $last->is_variadic ? $last : null;
    }

    /**
     * What writing the given expression through a reference costs the current scope.
     *
     * @return CapabilitySet
     */
    private static function getWriteCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Expr $expr,
    ): int {
        $root = $expr;

        while ($root instanceof Expr\ArrayDimFetch) {
            $root = $root->var;
        }

        if ($root instanceof Expr\Variable) {
            AssignmentAnalyzer::markCapturedByRefWrite($statements_analyzer, $context, $root);
        }

        if ($root instanceof Expr\Variable && is_string($root->name)) {
            return AssignmentAnalyzer::getExternalWriteCapabilities($context, '$' . $root->name);
        }

        if ($root instanceof Expr\StaticPropertyFetch) {
            return Capabilities::WRITE_GLOBALS;
        }

        if ($root instanceof Expr\PropertyFetch) {
            $is_this = MethodCallPurityAnalyzer::isReceiverThis($root->var);

            // a property of an object nobody else holds, like a fresh clone, is like a local
            if (!$is_this && $statements_analyzer->node_data->isPureCompatible($root->var)) {
                return Capabilities::NONE;
            }

            $object_type = $statements_analyzer->node_data->getType($root->var);
            $on_global_state = $object_type !== null && $object_type->from_global_state;

            $capabilities = $is_this ? Capabilities::WRITE_THIS_PROPS : Capabilities::WRITE_PROPS;

            return $on_global_state ? $capabilities | Capabilities::WRITE_GLOBALS : $capabilities;
        }

        // a temporary, or something Psalm cannot follow
        return Capabilities::WRITE_REFS;
    }
}
