<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_flip;
use function in_array;
use function is_string;
use function strtolower;

/**
 * An object passed to a call may be changed by it, or later by whatever the call let hold it: its type variables take
 * what may be put in it as bounds. This drops those bounds after a call that can do neither.
 *
 * @internal
 */
final class HandedObjectAnalyzer
{
    /**
     * What a call may do and still neither change an object it is given nor store it anywhere: not write-this-props
     * or write-refs, which can store it, nor io, which impure builtins keeping their arguments may be charged as.
     */
    private const HARMLESS_CAPABILITIES = Capabilities::READ_PROPS | Capabilities::READ_GLOBALS | Capabilities::TIME;

    /**
     * @param array<string, array{int, int}> $bounds_before_call see TypeVariableTracker::snapshotBounds()
     * @param FunctionLikeStorage|null $storage what is called, unless it is a callable value
     * @param list<Arg> $args
     * @param Union|null $callable_type the type of the callable value that is called
     */
    public static function forgetHandedObjects(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $bounds_before_call,
        ?FunctionLikeStorage $storage,
        TemplateResult $template_result,
        array $args,
        ?Union $callable_type = null,
    ): void {
        $type_variable_tracker = $statements_analyzer->type_variable_tracker;
        $handed_bounds = $type_variable_tracker->getHandedObjectBounds($bounds_before_call);

        if ($handed_bounds !== []
            && ($callable_type !== null
                ? self::callableLeavesArguments($callable_type)
                : $storage !== null && self::functionLikeLeavesArguments(
                    $statements_analyzer,
                    $storage,
                    $template_result,
                    $args,
                ))
            && !self::mayReadAfterException($statements_analyzer, $context)
        ) {
            $type_variable_tracker->dropHandedObjectBounds($handed_bounds);
        }
    }

    /**
     * @param list<Arg> $args
     */
    private static function functionLikeLeavesArguments(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        TemplateResult $template_result,
        array $args,
    ): bool {
        $codebase = $statements_analyzer->getCodebase();

        // a builtin may call the methods of its arguments (count()), and the capabilities of one known by reflection
        // only aren't those of its storage; a constructor gives back an object that may hold its arguments
        if ($storage->builtin
            || $storage->location === null
            || ($storage instanceof MethodStorage
                && ($storage->mutation_free_assumed
                    || strtolower((string) $storage->cased_name) === '__construct'
                    // a plugin may say that a call does more than the method declares
                    || $storage->defining_fqcln === null
                    || $codebase->methods->capabilities_provider->has($storage->defining_fqcln)))
        ) {
            return false;
        }

        return Capabilities::allowsAnyOf(
            self::HARMLESS_CAPABILITIES,
            CallPurityResolver::getOwnCapabilities($codebase, $storage, $template_result),
        )
            && self::givesNoObjectBack($storage->params, $storage->return_type)
            // a template of the class isn't inferred from the arguments
            && array_diff_key(array_flip($storage->purity_from_templates), $storage->template_types ?? []) === []
            && ($storage->purity_from_templates === []
                || self::passesHarmlessCallables($statements_analyzer, $storage, $args));
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function callableLeavesArguments(Union $callable_type): bool
    {
        return self::areHarmlessCallables($callable_type)
            && array_all(
                $callable_type->getAtomicTypes(),
                static fn(Atomic $callable): bool => ($callable instanceof TClosure || $callable instanceof TCallable)
                    && self::givesNoObjectBack($callable->params, $callable->return_type),
            );
    }

    /**
     * @psalm-pure
     */
    private static function areHarmlessCallables(Union $type): bool
    {
        return array_all(
            $type->getAtomicTypes(),
            static fn(Atomic $callable): bool => ($callable instanceof TClosure || $callable instanceof TCallable)
                && Capabilities::allowsAnyOf(self::HARMLESS_CAPABILITIES, $callable->getCapabilities()),
        );
    }

    /**
     * Whether each argument that a purity template may be inferred from is a callable whose purity is known
     *
     * @param list<Arg> $args
     * @psalm-capabilities read-props
     */
    private static function passesHarmlessCallables(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        array $args,
    ): bool {
        if (array_any($args, static fn(Arg $arg): bool => $arg->unpack)) {
            return false;
        }

        foreach ($storage->params as $param) {
            if ($param->type !== null && array_all(
                $param->type->getAtomicTypes(),
                static fn(Atomic $type): bool => $type instanceof Scalar
                    || $type instanceof TNull
                    || $type::class === TNamedObject::class,
            )) {
                continue;
            }

            $arg = $param->is_variadic
                ? null
                : ArgumentsAnalyzer::getArgForParam($args, $storage->params, $param->name);
            $arg_type = $arg !== null ? $statements_analyzer->node_data->getType($arg->value) : null;

            if ($arg_type === null || !self::areHarmlessCallables($arg_type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, FunctionLikeParameter>|null $params
     * @psalm-mutation-free
     */
    private static function givesNoObjectBack(?array $params, ?Union $return_type): bool
    {
        return $params !== null
            && !array_any($params, static fn(FunctionLikeParameter $param): bool => $param->by_ref)
            && $return_type !== null
            && self::holdsNoObject($return_type);
    }

    /**
     * Only scalars and arrays of them: not even a closure or an iterator, which may hold an object
     *
     * @psalm-pure
     */
    private static function holdsNoObject(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArray) {
                if (!self::holdsNoObject($atomic_type->type_params[1])) {
                    return false;
                }
            } elseif ($atomic_type instanceof TKeyedArray) {
                foreach ($atomic_type->properties as $property_type) {
                    if (!self::holdsNoObject($property_type)) {
                        return false;
                    }
                }

                if ($atomic_type->fallback_params !== null && !self::holdsNoObject($atomic_type->fallback_params[1])) {
                    return false;
                }
            } elseif (!$atomic_type instanceof Scalar
                && !$atomic_type instanceof TNull
                && !$atomic_type instanceof TVoid
                && !$atomic_type instanceof TNever
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The exception a call throws may hold its arguments, and whatever catches it change them. If the call isn't in a
     * try, the scope is left for good before that, and only a closure that captured its variables can still read them.
     */
    private static function mayReadAfterException(StatementsAnalyzer $statements_analyzer, Context $context): bool
    {
        $source = $statements_analyzer->getSource();

        if ($context->inside_try || $source instanceof ClosureAnalyzer) {
            return true;
        }

        $stmts = $source instanceof FunctionLikeAnalyzer
            ? $source->getFunctionLikeNode()->getStmts() ?? []
            : $statements_analyzer->getCodebase()->getStatementsForFile($statements_analyzer->getFilePath());

        return (new NodeFinder())->findFirst($stmts, self::capturesVariables(...)) !== null;
    }

    private static function capturesVariables(Node $node): bool
    {
        if ($node instanceof Closure) {
            return $node->uses !== [];
        }

        if (!$node instanceof ArrowFunction) {
            return false;
        }

        $param_names = [];

        foreach ($node->params as $param) {
            $param_names[] = $param->var instanceof Variable ? $param->var->name : null;
        }

        return (new NodeFinder())->findFirst(
            [$node->expr],
            static fn(Node $inner): bool => $inner instanceof Variable
                && (!is_string($inner->name) || !in_array($inner->name, $param_names, true)),
        ) !== null;
    }
}
