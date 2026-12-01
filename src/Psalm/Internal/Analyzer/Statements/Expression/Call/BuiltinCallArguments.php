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
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_intersect_key;
use function array_keys;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function ksort;
use function strtolower;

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
        $functions = $statements_analyzer->getCodebase()->functions;
        $function_id = strtolower($function_name->toString());

        if (!$function_name instanceof PhpParser\Node\Name\FullyQualified) {
            $qualified_id = strtolower(
                $functions->getFullyQualifiedFunctionNameFromString($function_name->toString(), $statements_analyzer),
            );

            if ($functions->functionExists($statements_analyzer, $qualified_id)) {
                $function_id = $qualified_id;
            }
        }

        return InternalCallMapHandler::inCallMap($function_id) ? $function_id : null;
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
                && self::mayWriteWhatOthersRead($statements_analyzer, $args, $context, $arg)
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

        if ($statements_analyzer->getCodebase()->analysis_php_version_id < 8_00_00
            // the arguments are analysed, and evaluated, in their order
            || self::mayWriteWhatOthersRead($statements_analyzer, $unpacked_args, $context)
        ) {
            return null;
        }

        $callables = InternalCallMapHandler::getCallablesFromCallMap($function_id);

        if ($callables === null || count($callables) !== 1) {
            return null;
        }

        $positional_args = [];

        foreach ($unpacked_args as $i => $arg) {
            $position = $arg->name === null ? $i : null;

            foreach ($arg->name === null ? [] : $callables[0]->params ?? [] as $offset => $param) {
                if (!$param->is_variadic && $param->name === $arg->name?->name) {
                    $position = $offset;
                }
            }

            if ($position === null || isset($positional_args[$position])) {
                return null;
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
                    && ($param->by_ref && ($param === ($params[$position] ?? null) || $param->is_variadic))
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether an argument may write a variable or a property another one reads ($reader, or any of them): what each
     * reads depends on the arguments evaluated before it
     *
     * @param array<int, PhpParser\Node\Arg> $args
     */
    private static function mayWriteWhatOthersRead(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        Context $context,
        ?PhpParser\Node\Arg $reader = null,
    ): bool {
        $finder = new NodeFinder();

        foreach ($args as $writer) {
            $calls = [];

            foreach (self::getEvaluatedNodes($writer->value) as $node) {
                if ($node instanceof PhpParser\Node\Expr\Assign
                    || $node instanceof PhpParser\Node\Expr\AssignRef
                    || $node instanceof PhpParser\Node\Expr\AssignOp
                    || $node instanceof PhpParser\Node\Expr\PreInc
                    || $node instanceof PhpParser\Node\Expr\PreDec
                    || $node instanceof PhpParser\Node\Expr\PostInc
                    || $node instanceof PhpParser\Node\Expr\PostDec
                    || $node instanceof PhpParser\Node\Expr\Include_
                    || $node instanceof PhpParser\Node\Expr\Eval_
                    || $node instanceof PhpParser\Node\Expr\Yield_
                    || $node instanceof PhpParser\Node\Expr\YieldFrom
                ) {
                    return true;
                }

                if ($node instanceof PhpParser\Node\Expr\CallLike) {
                    $calls[] = $node;
                }
            }

            if ($calls === []) {
                continue;
            }

            foreach ($reader === null ? $args : [$reader] as $read) {
                // a call may write properties, and the variables given to it by reference
                if ($read !== $writer
                    && ($finder->findFirst(
                        [$read->value],
                        static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\PropertyFetch
                            || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch,
                    ) !== null
                        || self::mayWriteVariablesOf($statements_analyzer, $calls, $read, $context))
                ) {
                    return true;
                }
            }
        }

        return false;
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
            $sub_nodes = $node->$name;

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
     * Whether the calls may write a variable the argument reads: one given to them, or any if they may run a closure,
     * which may take it by reference
     *
     * @param list<PhpParser\Node\Expr\CallLike> $calls
     */
    private static function mayWriteVariablesOf(
        StatementsAnalyzer $statements_analyzer,
        array $calls,
        PhpParser\Node\Arg $read,
        Context $context,
    ): bool {
        $read_names = self::getReadNames($read->value);

        if ($read_names === []) {
            return false;
        }

        $may_be_shared = array_any(
            array_keys($read_names),
            static fn(int|string $name): bool => isset($context->references_in_scope['$' . $name])
                || ($context->referenced_counts['$' . $name] ?? 0) > 0
                || isset($context->references_to_external_scope['$' . $name]),
        );

        foreach ($calls as $call) {
            if ($call->isFirstClassCallable()) {
                continue;
            }

            $function_id = $call instanceof PhpParser\Node\Expr\FuncCall && $call->name instanceof PhpParser\Node\Name
                ? self::getFunctionId($statements_analyzer, $call->name)
                : null;

            // what runs code of the project may write global variables and references, and these any variable
            if ($function_id === 'extract'
                || $function_id === 'parse_str'
                || $may_be_shared
                || ($function_id === null && $context->is_global)
                || ($call instanceof PhpParser\Node\Expr\FuncCall && !$call->name instanceof PhpParser\Node\Name)
            ) {
                return true;
            }

            $given = [];

            foreach ($call->getArgs() as $arg) {
                $given[] = $arg->value;
            }

            if ($call instanceof PhpParser\Node\Expr\MethodCall
                || $call instanceof PhpParser\Node\Expr\NullsafeMethodCall
            ) {
                $given[] = $call->var;
            }

            foreach ($given as $expr) {
                $given_names = self::getReadNames($expr);

                if (isset($read_names['']) || isset($given_names[''])
                    || !self::holdsNoClosure($expr, $context)
                    || array_intersect_key($given_names, $read_names) !== []
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The names of the variables an expression reads when it is evaluated, of those of a closure what it captures: ''
     * for one whose name isn't known
     *
     * @return array<string, true>
     */
    private static function getReadNames(PhpParser\Node $node): array
    {
        if ($node instanceof PhpParser\Node\Expr\Variable) {
            return is_string($node->name) ? [$node->name => true] : ['' => true];
        }

        $names = [];

        if ($node instanceof PhpParser\Node\Expr\Closure) {
            foreach ($node->uses as $use) {
                $names += self::getReadNames($use->var);
            }

            return $names;
        }

        foreach (self::getSubNodes($node) as $sub_node) {
            $names += self::getReadNames($sub_node);
        }

        if ($node instanceof PhpParser\Node\Expr\ArrowFunction) {
            foreach ($node->params as $param) {
                if ($param->var instanceof PhpParser\Node\Expr\Variable && is_string($param->var->name)) {
                    unset($names[$param->var->name]);
                }
            }
        }

        return $names;
    }

    /**
     * Whether the value of an expression is known to hold no closure, nor an object running one
     *
     * @psalm-capabilities read-props
     */
    private static function holdsNoClosure(PhpParser\Node\Expr $expr, Context $context): bool
    {
        if ($expr instanceof PhpParser\Node\Expr\Variable) {
            $type = is_string($expr->name) ? $context->vars_in_scope['$' . $expr->name] ?? null : null;

            return $type !== null && !$type->hasMixed() && array_all(
                $type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof Scalar || $atomic instanceof TNull,
            );
        }

        if ($expr instanceof PhpParser\Node\Expr\Array_) {
            return array_all(
                $expr->items,
                static fn(PhpParser\Node\ArrayItem $item): bool => self::holdsNoClosure($item->value, $context),
            );
        }

        return $expr instanceof PhpParser\Node\Scalar
            || $expr instanceof PhpParser\Node\Expr\ClassConstFetch
            || $expr instanceof PhpParser\Node\Expr\ConstFetch
            || $expr instanceof PhpParser\Node\Expr\Cast\Int_
            || $expr instanceof PhpParser\Node\Expr\Cast\String_
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Concat;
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
