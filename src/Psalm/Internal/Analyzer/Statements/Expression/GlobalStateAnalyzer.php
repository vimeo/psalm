<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Issue\CodeIssue;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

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
     * Forgets what an earlier analysis of the call recorded: the body of a trait is analysed once per class that uses
     * it. Each callee of the call then adds to the attribute, so this runs once, before the first one.
     */
    public static function resetCall(Expr\CallLike $stmt): void
    {
        // a call that never had the attribute is not written: it may be in memory shared by the forked workers
        if ($stmt->getAttribute(self::ATTRIBUTE) === true) {
            $stmt->setAttribute(self::ATTRIBUTE, false);
        }
    }

    /**
     * A call analysed as another one returns a value reached from global state if that call does
     */
    public static function forwardCall(Expr\CallLike $analyzed_call, Expr\CallLike $stmt): void
    {
        if ($analyzed_call->getAttribute(self::ATTRIBUTE) === true) {
            $stmt->setAttribute(self::ATTRIBUTE, true);
        }
    }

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

        if ($stmt instanceof Expr\CallLike && $stmt->getAttribute(self::ATTRIBUTE) === true) {
            self::mark($statements_analyzer, $stmt, $context);

            return;
        }

        // an array holds the objects of its items, and the items taken by reference
        if ($stmt instanceof Expr\Array_) {
            foreach ($stmt->items as $item) {
                $item_type = $statements_analyzer->node_data->getType($item->value);

                if ($item_type !== null
                    && $item_type->from_global_state
                    && ($item->byRef || !$item_type->holdsNoObject())
                ) {
                    self::mark($statements_analyzer, $stmt, $context);

                    return;
                }
            }
        }
    }

    /**
     * Whether a shallow copy of the value may still share an object with it: one that the properties of its objects
     * hold. A class that isn't final may be extended with properties that hold one.
     *
     * @psalm-capabilities read-props
     */
    public static function copyMayShareObjects(Codebase $codebase, Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ((new Union([$atomic_type]))->holdsNoObject()) {
                continue;
            }

            if (!$atomic_type instanceof TNamedObject
                || $atomic_type->extra_types !== []
                || !$codebase->classlike_storage_provider->has($atomic_type->value)
            ) {
                return true;
            }

            $class_storage = $codebase->classlike_storage_provider->get($atomic_type->value);

            if (!$class_storage->final) {
                return true;
            }

            foreach ($class_storage->appearing_property_ids as $property_id) {
                $property_storage = $codebase->properties->getStorage($property_id);

                if (!$property_storage->is_static
                    && ($property_storage->type === null || !$property_storage->type->holdsNoObject())
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The type of an item of $holder, which is reached from global state if $holder is: its objects are, and the item
     * itself if it is taken by reference
     *
     * @psalm-pure
     */
    public static function propagateToItem(Union $item, ?Union $holder, bool $by_ref = false): Union
    {
        return $holder !== null
            && $holder->from_global_state
            && !$item->from_global_state
            && ($by_ref || !$item->holdsNoObject())
            ? $item->setProperties(['from_global_state' => true])
            : $item;
    }

    /**
     * Whether the value holds an object that is no enum case
     *
     * @psalm-capabilities read-props
     */
    private static function mayBeMutated(Union $type, Codebase $codebase): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNamedObject
                && $codebase->classlike_storage_provider->has($atomic_type->value)
                && $codebase->classlike_storage_provider->get($atomic_type->value)->is_enum
            ) {
                continue;
            }

            if (!(new Union([$atomic_type]))->holdsNoObject()) {
                return true;
            }
        }

        return false;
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
     * reached from global state lets it mutate global state. A value without objects is copied,
     * unless it is passed by reference, and an enum case has nothing to mutate.
     *
     * @param array<int, Arg|PhpParser\Node\VariadicPlaceholder> $args
     * @param array<int, FunctionLikeParameter>|null $params the callee's parameters, null when unknown
     * @param CapabilitySet $callee_capabilities
     * @param class-string<CodeIssue> $issue_class
     */
    public static function checkArguments(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
        ?array $params,
        int $callee_capabilities,
        string $issue_class,
        string $callee,
    ): void {
        if (($callee_capabilities & Capabilities::WRITE_PROPS) === 0
            // the call itself is reported when it is not allowed
            || !Capabilities::allowsAnyOf($context->capabilities, $callee_capabilities)
        ) {
            return;
        }

        foreach ($args as $offset => $arg) {
            if (!$arg instanceof Arg) {
                continue;
            }

            $arg_type = $statements_analyzer->node_data->getType($arg->value);

            if ($arg_type !== null && $arg_type->from_global_state) {
                $may_be_mutated = $params === null
                    || self::mayBeMutated($arg_type, $statements_analyzer->codebase)
                    || ArgumentsAnalyzer::passesByReference($params, [$offset => $arg]);

                $statements_analyzer->signalMutation(
                    $may_be_mutated ? Capabilities::WRITE_GLOBALS : Capabilities::NONE,
                    $context,
                    'passing a value reached from global state to ' . $callee . ', which may mutate it,',
                    $issue_class,
                    $arg->value,
                    // a function inferred to do less has more of its calls specialized by the taint analysis
                    Capabilities::WRITE_GLOBALS,
                );
            }
        }
    }
}
