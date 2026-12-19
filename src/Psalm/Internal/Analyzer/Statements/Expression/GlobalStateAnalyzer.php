<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Issue\CodeIssue;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeStorage;

use function is_string;

/**
 * Tracks the values reached from global state (static properties, superglobals, `global`
 * variables, and what callees that read globals return), the way Hack's `readonly` does for
 * values read under `read_globals`: mutating such a value mutates global state, which needs
 * the write-globals capability, not just write-props.
 *
 * The property {@see \Psalm\Type\Union::$from_global_state} carries this through assignments and
 * along property, array and method chains.
 *
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class GlobalStateAnalyzer
{
    /** The attribute a call analyzer sets on its node when the callee may read globals. */
    public const ATTRIBUTE = 'from_global_state';

    /**
     * Marks the value of an expression that has just been analysed when it is reached from
     * global state.
     */
    public static function propagate(
        StatementsAnalyzer $statements_analyzer,
        Expr $stmt,
        Context $context,
    ): void {
        if ($stmt instanceof Expr\StaticPropertyFetch) {
            self::mark($statements_analyzer, $stmt, $context);

            return;
        }

        if ($stmt instanceof Expr\Variable) {
            if (is_string($stmt->name)) {
                $var_id = '$' . $stmt->name;

                if (VariableFetchAnalyzer::isSuperGlobal($var_id) || isset($context->referenced_globals[$var_id])) {
                    self::mark($statements_analyzer, $stmt, $context);
                }
            }

            return;
        }

        if ($stmt instanceof Expr\PropertyFetch
            || $stmt instanceof Expr\NullsafePropertyFetch
            || $stmt instanceof Expr\ArrayDimFetch
            || $stmt instanceof Expr\MethodCall
            || $stmt instanceof Expr\NullsafeMethodCall
        ) {
            $source_type = $statements_analyzer->node_data->getType($stmt->var);

            if ($source_type !== null && $source_type->from_global_state) {
                self::mark($statements_analyzer, $stmt, $context);

                return;
            }
        }

        if ($stmt->getAttribute(self::ATTRIBUTE) === true) {
            self::mark($statements_analyzer, $stmt, $context);
        }
    }

    /**
     * What writing a value reached from global state only may write: the global state of a value a callee returned,
     * which the `<capabilityRestrictions>` don't count (see FunctionLikeAnalyzer::recordCapabilityUse()). A static
     * property, a superglobal, a `global` variable, or an item or a property under one is global state.
     *
     * @return CapabilitySet
     * @psalm-mutation-free
     */
    public static function getAssumedGlobalWrite(
        StatementsAnalyzer $statements_analyzer,
        Expr $expr,
        Context $context,
    ): int {
        if ($statements_analyzer->getCodebase()->config->restricted_capabilities === Capabilities::NONE) {
            return Capabilities::NONE;
        }

        while ($expr instanceof Expr\PropertyFetch
            || $expr instanceof Expr\NullsafePropertyFetch
            || $expr instanceof Expr\ArrayDimFetch
        ) {
            $expr = $expr->var;
        }

        return $expr instanceof Expr\StaticPropertyFetch
            || ($expr instanceof Expr\Variable
                && is_string($expr->name)
                && (VariableFetchAnalyzer::isSuperGlobal('$' . $expr->name)
                    || isset($context->referenced_globals['$' . $expr->name])))
            || self::isBoundToGlobal($context, $expr)
            ? Capabilities::NONE
            : Capabilities::WRITE_GLOBALS;
    }

    /**
     * Whether an expression is a variable that may be bound to a global where it is used (`global`, until unset() or a
     * binding by reference ends it, in a branch too), or a property or an item under one: global state, also once its
     * type is narrowed
     *
     * @psalm-mutation-free
     */
    public static function isBoundToGlobal(Context $context, Expr $expr): bool
    {
        while ($expr instanceof Expr\PropertyFetch
            || $expr instanceof Expr\NullsafePropertyFetch
            || $expr instanceof Expr\ArrayDimFetch
        ) {
            $expr = $expr->var;
        }

        return $expr instanceof Expr\Variable
            && is_string($expr->name)
            && isset($context->possibly_bound_globals['$' . $expr->name]);
    }

    private static function mark(StatementsAnalyzer $statements_analyzer, Expr $stmt, Context $context): void
    {
        $type = $statements_analyzer->node_data->getType($stmt);

        if ($type !== null && !$type->from_global_state) {
            $statements_analyzer->node_data->setType($stmt, $type->setProperties(['from_global_state' => true]));
        }

        // the variable the expression stands for (`Foo::$bar`, `$_GET`), for its later reads
        $var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($var_id !== null
            && isset($context->vars_in_scope[$var_id])
            && !$context->vars_in_scope[$var_id]->from_global_state
        ) {
            $context->vars_in_scope[$var_id] = $context->vars_in_scope[$var_id]
                ->setProperties(['from_global_state' => true]);
        }
    }

    /**
     * A callee that may write properties may mutate the objects it is given: passing it one
     * reached from global state lets it mutate global state.
     *
     * @param array<Arg|PhpParser\Node\VariadicPlaceholder> $args
     * @param CapabilitySet $callee_capabilities
     * @param class-string<CodeIssue> $issue_class
     * @param ?FunctionLikeStorage $callee_storage the callee, when it is known
     */
    public static function checkArguments(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
        int $callee_capabilities,
        string $issue_class,
        string $callee,
        ?FunctionLikeStorage $callee_storage = null,
    ): void {
        if (($callee_capabilities & Capabilities::WRITE_PROPS) === 0
            // the call itself is reported when it is not allowed
            || !Capabilities::allowsAnyOf($context->capabilities, $callee_capabilities)
        ) {
            return;
        }

        $config = $statements_analyzer->getCodebase()->config;

        foreach ($args as $arg) {
            if (!$arg instanceof Arg) {
                continue;
            }

            $arg_type = $statements_analyzer->node_data->getType($arg->value);

            if ($arg_type !== null && $arg_type->from_global_state) {
                $statements_analyzer->signalMutation(
                    Capabilities::WRITE_GLOBALS,
                    $context,
                    'passing a value reached from global state to ' . $callee . ', which may mutate it,',
                    $issue_class,
                    $arg->value,
                    // a callee that could do anything is not known to write the value, nor is code that doesn't run
                    // with the restricted code
                    assumed_capabilities: $config->restricted_capabilities === Capabilities::NONE
                        ? Capabilities::NONE
                        : (Capabilities::allowsAnyOf(
                            $callee_capabilities,
                            Capabilities::ALL & ~Capabilities::RECEIVER_LOCAL,
                        ) || ($callee_storage?->location !== null
                            && !$config->followsCapabilitiesInPath($callee_storage->location->file_path))
                            ? Capabilities::WRITE_GLOBALS
                            : self::getAssumedGlobalWrite($statements_analyzer, $arg->value, $context)),
                );
            }
        }
    }
}
