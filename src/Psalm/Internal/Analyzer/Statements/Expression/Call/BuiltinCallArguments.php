<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use PhpParser\NodeFinder;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Node\Expr\VirtualArrayDimFetch;
use Psalm\Node\Expr\VirtualFuncCall;
use Psalm\Node\Scalar\VirtualInt;
use Psalm\Node\Scalar\VirtualString;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualIdentifier;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_search;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function ksort;
use function min;

use const PHP_INT_MAX;

/**
 * The arguments of the calls of builtin functions by the position of their parameters: what is known of the builtins
 * (types, taints, the callables they call) is known by position.
 *
 * @internal
 */
final class BuiltinCallArguments
{
    /** The arguments an unpacked array is taken for */
    private const MAX_UNPACKED_ARGS = 20;

    /** The attribute of the arguments that are elements of an unpacked array literal */
    private const FROM_LITERAL = 'psalm_unpacked_literal';

    /**
     * The call with the arguments it names, and those of the arrays of known elements it unpacks, given by position, or
     * the call itself if there are none or their positions aren't known
     */
    public static function getPositionalCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Name $function_name,
        Context $context,
    ): PhpParser\Node\Expr\FuncCall {
        if ($stmt->isFirstClassCallable() || $stmt->isPartialFunctionApplication()) {
            return $stmt;
        }

        $args = $stmt->getArgs();

        if (!array_any(
            $args,
            static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack || $arg->name !== null,
        )) {
            return $stmt;
        }

        $function_id = self::getFunctionId($statements_analyzer, $function_name);
        $positional_args = $function_id === null
            ? null
            : self::getPositionalArgs($statements_analyzer, $function_id, $args, $context);

        return $positional_args === null
            ? $stmt
            : new VirtualFuncCall($stmt->name, $positional_args, $stmt->getAttributes());
    }

    /**
     * @return lowercase-string|null
     */
    private static function getFunctionId(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Name $function_name,
    ): ?string {
        $function_id = $statements_analyzer->codebase->functions->getCalledFunctionId(
            $function_name,
            $statements_analyzer,
        );

        // clone() has a syntax of its own
        return $function_id !== 'clone' && InternalCallMapHandler::inCallMap($function_id) ? $function_id : null;
    }

    /**
     * @param lowercase-string $function_id
     * @param list<PhpParser\Node\Arg> $args
     * @return list<PhpParser\Node\Arg>|null
     */
    private static function getPositionalArgs(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        array $args,
        Context $context,
    ): ?array {
        $unpacked_args = [];

        foreach ($args as $arg) {
            // the arguments before it may write the variable it unpacks
            if ($arg->unpack
                && !$arg->value instanceof PhpParser\Node\Expr\Array_
                && self::dependOnTheirOrder($statements_analyzer, $args)
            ) {
                return null;
            }

            $elements = $arg->unpack ? self::getUnpackedArgs($statements_analyzer, $arg, $context) : [$arg];

            if ($elements === null) {
                return null;
            }

            $unpacked_args = [...$unpacked_args, ...$elements];
        }

        if (!array_any($unpacked_args, static fn(PhpParser\Node\Arg $arg): bool => $arg->name !== null)) {
            return self::takeReferencesToLiterals($function_id, $unpacked_args) ? null : $unpacked_args;
        }

        if ($statements_analyzer->codebase->analysis_php_version_id < 8_00_00) {
            return null;
        }

        $callables = InternalCallMapHandler::getCallablesFromCallMap($function_id);

        if ($callables === null) {
            return null;
        }

        $positional_args = [];

        foreach ($unpacked_args as $i => $arg) {
            $position = $arg->name === null ? $i : self::getPositionOfParam($callables, $arg->name->name);

            if ($position === null || isset($positional_args[$position])) {
                return null;
            }

            // the arguments are analysed, and evaluated, in their order, but array_map() has its arrays analysed before
            // its callback, whichever comes first
            if ($function_id !== 'array_map') {
                foreach ($positional_args as $previous_position => $previous_arg) {
                    if ($previous_position > $position
                        && self::dependOnTheirOrder($statements_analyzer, [$previous_arg, $arg])
                    ) {
                        return null;
                    }
                }
            }

            $positional_args[$position] = $arg->name === null
                ? $arg
                : new VirtualArg($arg->value, $arg->byRef, false, $arg->getAttributes());
        }

        ksort($positional_args);
        $given_args = [];

        foreach ($positional_args as $position => $arg) {
            if ($position !== count($given_args)) {
                // the parameter before it takes its default value
                return null;
            }

            $given_args[] = $arg;
        }

        return self::takeReferencesToLiterals($function_id, $given_args) ? null : $given_args;
    }

    /**
     * The position of the parameter of a name, null if no signature has one or if they name the parameters up to it
     * differently: a variadic parameter takes no name, though Psalm gives some to the arguments it splits it into
     *
     * @param non-empty-list<TCallable> $callables the signatures of a builtin
     * @psalm-mutation-free
     */
    private static function getPositionOfParam(array $callables, string $name): ?int
    {
        $names = [];
        $agreed_count = PHP_INT_MAX;

        foreach ($callables as $callable) {
            foreach ($callable->params ?? [] as $offset => $param) {
                $names[$offset] ??= $param->name;

                if (($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0 || $names[$offset] !== $param->name) {
                    $agreed_count = min($agreed_count, $offset);
                }
            }
        }

        $position = array_search($name, $names, true);

        return $position !== false && $position < $agreed_count ? $position : null;
    }

    /**
     * Whether a parameter taken by reference is given an element of an array literal, which is a copy
     *
     * @param lowercase-string $function_id
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function takeReferencesToLiterals(string $function_id, array $args): bool
    {
        foreach (InternalCallMapHandler::getCallablesFromCallMap($function_id) ?? [] as $callable) {
            foreach ($args as $position => $arg) {
                $params = $callable->params ?? [];
                $param = $params[$position] ?? ($params === [] ? null : $params[count($params) - 1]);

                if ($arg->getAttribute(self::FROM_LITERAL) === true
                    && $param !== null
                    && (($param->flags & FunctionLikeParameter::BY_REF) !== 0 && ($param === ($params[$position] ?? null) || ($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0))
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the value of an argument may depend on those evaluated before it: the arguments may run code that writes
     * what another reads, unless only one of them does and the others read nothing
     *
     * @param array<int, PhpParser\Node\Arg> $args
     */
    public static function dependOnTheirOrder(StatementsAnalyzer $statements_analyzer, array $args): bool
    {
        $writing_arg = null;

        foreach ($args as $arg) {
            if (self::mayWrite($statements_analyzer, $arg->value)) {
                if ($writing_arg !== null) {
                    return true;
                }

                $writing_arg = $arg;
            }
        }

        return $writing_arg !== null && array_any(
            $args,
            static fn(PhpParser\Node\Arg $arg): bool => $arg !== $writing_arg && self::readsState($arg->value),
        );
    }

    /**
     * Whether evaluating an expression may write variables or properties, or run code of the project, which may
     */
    private static function mayWrite(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr $expr): bool
    {
        return array_any(
            self::getEvaluatedNodes($expr),
            static fn(PhpParser\Node $node): bool => ExpressionIdentifier::isVarWrite($node)
                || $node instanceof PhpParser\Node\Expr\Include_
                || $node instanceof PhpParser\Node\Expr\Eval_
                || $node instanceof PhpParser\Node\Expr\Yield_
                || $node instanceof PhpParser\Node\Expr\YieldFrom
                || $node instanceof PhpParser\Node\Expr\BinaryOp\Pipe
                || ($node instanceof PhpParser\Node\Expr\CallLike
                    && !$node->isFirstClassCallable()
                    && !self::onlyReads($statements_analyzer, $node)),
        );
    }

    /**
     * Whether a call is of a builtin function that writes no variable and is only given scalars, so runs no code of the
     * project
     */
    private static function onlyReads(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\CallLike $call,
    ): bool {
        $function_id = $call instanceof PhpParser\Node\Expr\FuncCall && $call->name instanceof PhpParser\Node\Name
            ? self::getFunctionId($statements_analyzer, $call->name)
            : null;

        if ($function_id === null || $function_id === 'extract' || $function_id === 'parse_str') {
            return false;
        }

        foreach (InternalCallMapHandler::getCallablesFromCallMap($function_id) ?? [] as $callable) {
            foreach ($callable->params ?? [] as $param) {
                if (($param->flags & FunctionLikeParameter::BY_REF) !== 0
                    || $param->type === null
                    || !array_all(
                        $param->type->getAtomicTypes(),
                        static fn(Atomic $atomic): bool => $atomic instanceof Scalar || $atomic instanceof TNull,
                    )
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether evaluating an expression reads a variable or a property, or is a closure that captures one or reads one
     * of its object or a class
     */
    private static function readsState(PhpParser\Node $node): bool
    {
        if (!$node instanceof PhpParser\Node\FunctionLike) {
            return self::isRead($node) || array_any(self::getSubNodes($node), self::readsState(...));
        }

        if ($node instanceof PhpParser\Node\Expr\Closure && $node->uses !== []) {
            return true;
        }

        $param_names = ['this' => false];

        foreach ($node->getParams() as $param) {
            if ($param->var instanceof PhpParser\Node\Expr\Variable && is_string($param->var->name)) {
                $param_names[$param->var->name] = true;
            }
        }

        // an arrow function captures the variables of its body that aren't its parameters
        $captures = $node instanceof PhpParser\Node\Expr\ArrowFunction;

        return (new NodeFinder())->findFirst(
            self::getSubNodes($node),
            static fn(PhpParser\Node $sub_node): bool => $sub_node instanceof PhpParser\Node\Expr\Variable
                ? (is_string($sub_node->name) ? ($param_names[$sub_node->name] ?? !$captures) === false : true)
                : self::isRead($sub_node) || $sub_node instanceof PhpParser\Node\Stmt\Global_,
        ) !== null;
    }

    /**
     * @psalm-pure
     */
    private static function isRead(PhpParser\Node $node): bool
    {
        return $node instanceof PhpParser\Node\Expr\Variable
            || $node instanceof PhpParser\Node\Expr\PropertyFetch
            || $node instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch;
    }

    /**
     * The nodes an expression evaluates: not the body of a closure, which runs later
     *
     * @return list<PhpParser\Node>
     */
    private static function getEvaluatedNodes(PhpParser\Node $node): array
    {
        if ($node instanceof PhpParser\Node\FunctionLike) {
            return [];
        }

        $nodes = [$node];

        foreach (self::getSubNodes($node) as $sub_node) {
            $nodes = [...$nodes, ...self::getEvaluatedNodes($sub_node)];
        }

        return $nodes;
    }

    /**
     * @return list<PhpParser\Node>
     */
    private static function getSubNodes(PhpParser\Node $node): array
    {
        $nodes = [];

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed */
            $sub_nodes = $node->{$name};

            /** @var mixed $sub_node */
            foreach (is_array($sub_nodes) ? $sub_nodes : [$sub_nodes] as $sub_node) {
                if ($sub_node instanceof PhpParser\Node) {
                    $nodes[] = $sub_node;
                }
            }
        }

        return $nodes;
    }

    /**
     * The arguments an unpacked array gives, if its elements are known
     *
     * @return list<PhpParser\Node\Arg>|null
     */
    private static function getUnpackedArgs(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $arg,
        Context $context,
    ): ?array {
        $keys = $arg->value instanceof PhpParser\Node\Expr\Array_
            ? self::getElementsOfLiteral($arg->value)
            : self::getElementsOfVariable($statements_analyzer, $arg, $context);

        if ($keys === null || count($keys) > self::MAX_UNPACKED_ARGS) {
            return null;
        }

        $args = [];

        foreach ($keys as $key => $value) {
            // no parameter has an empty name
            if ($key === '') {
                return null;
            }

            $args[] = new VirtualArg(
                $value,
                false,
                false,
                [...$arg->getAttributes(), self::FROM_LITERAL => $arg->value instanceof PhpParser\Node\Expr\Array_],
                is_int($key) ? null : new VirtualIdentifier($key, $arg->getAttributes()),
            );
        }

        return $args;
    }

    /**
     * @return array<array-key, PhpParser\Node\Expr>|null
     * @psalm-capabilities read-props
     */
    private static function getElementsOfLiteral(PhpParser\Node\Expr\Array_ $array): ?array
    {
        $elements = [];

        foreach ($array->items as $item) {
            if ($item->unpack || $item->byRef) {
                return null;
            }

            if ($item->key === null) {
                $elements[] = $item->value;
            } elseif ($item->key instanceof PhpParser\Node\Scalar\String_ && !isset($elements[$item->key->value])) {
                $elements[$item->key->value] = $item->value;
            } else {
                return null;
            }
        }

        return $elements;
    }

    /**
     * @return array<array-key, PhpParser\Node\Expr>|null
     */
    private static function getElementsOfVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $arg,
        Context $context,
    ): ?array {
        $var_id = $arg->value instanceof PhpParser\Node\Expr\Variable
            ? ExpressionIdentifier::getExtendedVarId(
                $arg->value,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            )
            : null;
        $type = $var_id === null ? null : $context->vars_in_scope[$var_id] ?? null;

        if ($type === null
            || !$type->isSingleAtomic()
            || $type->possibly_undefined
            || $type->containsFromTypeVariable()
            || !($array = $type->getSingleAtomic()) instanceof TKeyedArray
            || $array->fallback_params !== null
            || array_any($array->properties, static fn(Union $property): bool => $property->possibly_undefined)
        ) {
            return null;
        }

        $elements = [];

        foreach ($array->properties as $key => $_) {
            if (is_int($key) && !$array->is_list) {
                // their order isn't known
                return null;
            }

            $elements[$key] = new VirtualArrayDimFetch(
                $arg->value,
                is_int($key)
                    ? new VirtualInt($key, $arg->value->getAttributes())
                    : new VirtualString($key, $arg->value->getAttributes()),
                $arg->value->getAttributes(),
            );
        }

        return $elements;
    }
}
