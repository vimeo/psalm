<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\VariadicPlaceholder;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\StaticPropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\InvalidNamedArgument;
use Psalm\Issue\ParseError;
use Psalm\Issue\TooFewArguments;
use Psalm\Issue\TooManyArguments;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\PartialApplication;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_pop;
use function count;
use function end;
use function str_contains;
use function strtolower;

/**
 * Analyzes a partial function application (`f(1, ?)`): the callee as the first-class callable the closure is
 * created from (nothing is called), the bound arguments once, and the closure type from the parameters left open.
 *
 * @internal
 */
final class PartialApplicationAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PartialApplication $stmt,
        Context $context,
    ): bool {
        $codebase = $statements_analyzer->codebase;
        $code_location = new CodeLocation($statements_analyzer, $stmt);

        self::checkPhpVersion($statements_analyzer, $stmt);

        $compile_error = self::getCompileError($stmt);

        if ($compile_error !== null) {
            IssueBuffer::maybeAdd(
                new ParseError($compile_error, $code_location),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $closure = null;

        if ($stmt->call instanceof New_) {
            if ($stmt->call->class instanceof Expr
                && ExpressionAnalyzer::analyze($statements_analyzer, $stmt->call->class, $context) === false
            ) {
                return false;
            }
        } else {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->call, $context) === false) {
                return false;
            }

            $callee_type = $statements_analyzer->node_data->getType($stmt->call);

            if ($compile_error === null
                && $callee_type
                && $callee_type->isSingleAtomic()
                && ($atomic = $callee_type->getSingleAtomic()) instanceof TClosure
                && $atomic->params !== null
            ) {
                // the first-class callable of a generic function binds its parameters as at the templates' bounds
                $closure = $atomic->callable_id !== null
                    ? CallableTemplates::atBounds($codebase, $atomic)
                    : $atomic;
            }
        }

        $binding = null;

        if ($closure) {
            $signature = self::getCallMapSignature($statements_analyzer, $stmt->args, $closure);
            $closure = $signature ?? $closure;

            $method_id = self::getMethodId($statements_analyzer, $stmt, $context);
            // the closure of a method has the method's id, which the method call gives cased
            $function_id = $closure->callable_id !== null && !str_contains($closure->callable_id, '::')
                ? $closure->callable_id
                : null;
            $binding = self::bind(
                $statements_analyzer,
                $stmt,
                $closure,
                $function_id ?? ($method_id !== null ? (string) $method_id : null),
                $function_id
                    ?? ($method_id !== null ? $codebase->methods->getCasedMethodId($method_id) : 'the closure'),
                $code_location,
                $signature !== null,
            );
        }

        foreach ($stmt->args as $offset => $arg) {
            if ($arg instanceof Arg
                && self::analyzeBoundArg(
                    $statements_analyzer,
                    $arg,
                    $binding['bound'][$offset] ?? null,
                    $context,
                ) === false
            ) {
                return false;
            }
        }

        $type = Type::getClosure();

        if ($closure
            && $binding
            && $binding['params'] !== null
            && !self::hasTemplates($statements_analyzer, $closure)
        ) {
            $type = new Union([new TClosure($binding['params'], $closure->return_type, $closure->purity)]);
        }

        $statements_analyzer->node_data->setType($stmt, $type);

        if ($codebase->store_node_types
            && !$context->collect_initializations
        ) {
            $codebase->analyzer->addNodeType($statements_analyzer->getFilePath(), $stmt, $type->getId());
        }

        return true;
    }

    public static function checkPhpVersion(StatementsAnalyzer $statements_analyzer, PartialApplication $stmt): void
    {
        if (StatementsProvider::getPhpVersionIdOfFile(
            $statements_analyzer->codebase,
            $statements_analyzer->getFilePath(),
        ) < 8_06_00) {
            IssueBuffer::maybeAdd(
                new ParseError(
                    'Partial function application requires PHP 8.6',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getCompileError(PartialApplication $stmt): ?string
    {
        $call = $stmt->call;

        if ($call instanceof New_) {
            return 'Cannot create Closure for new expression';
        }

        // PHP checks the object chain of a method call only: the class of a static call may be a nullsafe expression
        if ($call instanceof NullsafeMethodCall
            || ($call instanceof MethodCall && self::isShortCircuited($call->var))
        ) {
            return 'Cannot combine nullsafe operator with Closure creation';
        }

        $has_named = false;
        $has_variadic_placeholder = false;

        foreach ($stmt->args as $arg) {
            if ($has_variadic_placeholder) {
                return $arg instanceof VariadicPlaceholder
                    ? 'Variadic placeholder may only appear once'
                    : 'Variadic placeholder must be last';
            }

            if ($arg instanceof VariadicPlaceholder) {
                $has_variadic_placeholder = true;
            } elseif ($arg instanceof Arg && $arg->unpack) {
                return 'Cannot combine partial application and unpacking';
            } elseif ($arg->name !== null) {
                $has_named = true;
            } elseif ($has_named) {
                return 'Cannot use positional argument after named argument';
            }
        }

        return null;
    }

    /**
     * Whether a nullsafe operator short-circuits the chain, as PHP's compiler sees it: parentheses don't end the
     * chain, and the class of a static call or property within it is part of it
     *
     * @psalm-capabilities read-props
     */
    private static function isShortCircuited(Expr $expr): bool
    {
        while (true) {
            if ($expr instanceof NullsafeMethodCall || $expr instanceof NullsafePropertyFetch) {
                return true;
            }

            if ($expr instanceof MethodCall || $expr instanceof PropertyFetch || $expr instanceof ArrayDimFetch) {
                $expr = $expr->var;
            } elseif (($expr instanceof StaticCall || $expr instanceof StaticPropertyFetch)
                && $expr->class instanceof Expr
            ) {
                $expr = $expr->class;
            } else {
                return false;
            }
        }
    }

    /**
     * The signatures of the callmap function $function_id, when it has several and no stub gives it one
     *
     * @return non-empty-list<TCallable>|null
     */
    private static function getCallMapSignatures(StatementsAnalyzer $statements_analyzer, string $function_id): ?array
    {
        if (!InternalCallMapHandler::inCallMap($function_id)
            || $statements_analyzer->codebase->functions->hasStubbedFunction($function_id)
        ) {
            return null;
        }

        $callables = InternalCallMapHandler::getCallablesFromCallMap($function_id) ?? [];

        return count($callables) > 1 ? $callables : null;
    }

    /**
     * The closure of the one signature of a callmap function with several that takes as many arguments as the
     * application, or the call of its first-class callable, writes (`version_compare(?, '8.6', '>=')` is the one with
     * an operator), if there is one
     *
     * @param array<Arg|ArgPlaceholder|VariadicPlaceholder> $args
     */
    public static function getCallMapSignature(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        TClosure $closure,
    ): ?TClosure {
        if ($closure->callable_id === null || str_contains($closure->callable_id, '::')) {
            return null;
        }

        $callables = self::getCallMapSignatures($statements_analyzer, $closure->callable_id);

        if ($callables === null) {
            return null;
        }

        $arg_count = 0;

        foreach ($args as $arg) {
            // a named argument or `...` doesn't tell how many parameters there are
            if ($arg instanceof VariadicPlaceholder || $arg->name !== null || ($arg instanceof Arg && $arg->unpack)) {
                return null;
            }

            $arg_count++;
        }

        $matching = null;

        foreach ($callables as $callable) {
            $params = $callable->params ?? [];
            $required = 0;
            $has_variadic = false;

            foreach ($params as $param) {
                $required += ($param->flags & FunctionLikeParameter::IS_OPTIONAL) !== 0 || ($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0 ? 0 : 1;
                $has_variadic = $has_variadic || ($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0;
            }

            if ($arg_count < $required || (!$has_variadic && $arg_count > count($params))) {
                continue;
            }

            if ($matching !== null) {
                return null;
            }

            $matching = $callable;
        }

        return $matching === null
            ? null
            : new TClosure(
                $matching->params,
                $matching->return_type === null
                    ? null
                    : FunctionCallReturnTypeFetcher::ignoreFalse(
                        $statements_analyzer->codebase,
                        $closure->callable_id,
                        $matching->return_type,
                    ),
                $closure->purity,
                callable_id: $closure->callable_id,
            );
    }

    /**
     * The method the first-class callable of a method call refers to, when its class is known
     *
     * @psalm-capabilities read-props
     */
    private static function getMethodId(
        StatementsAnalyzer $statements_analyzer,
        PartialApplication $stmt,
        Context $context,
    ): ?MethodIdentifier {
        $call = $stmt->call;

        if (!($call instanceof MethodCall || $call instanceof StaticCall) || !$call->name instanceof Identifier) {
            return null;
        }

        if ($call instanceof MethodCall) {
            $var_type = $statements_analyzer->node_data->getType($call->var);
            $fq_class_name = $var_type
                && $var_type->isSingleAtomic()
                && ($atomic = $var_type->getSingleAtomic()) instanceof TNamedObject
                ? $atomic->value
                : null;
        } elseif ($call->class instanceof Name) {
            $fq_class_name = CallableStringResolver::getClassInScope(
                $statements_analyzer->codebase,
                ClassLikeAnalyzer::getFQCLNFromNameObject($call->class, $statements_analyzer->getAliases()),
                $context->self,
            );
        } else {
            return null;
        }

        $codebase = $statements_analyzer->codebase;

        if ($fq_class_name === null
            || !$codebase->classlike_storage_provider->has($codebase->classlikes->getUnAliasedName($fq_class_name))
        ) {
            return null;
        }

        return $codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($fq_class_name, strtolower($call->name->name)),
            true,
        );
    }

    /**
     * Maps the arguments and placeholders to the parameters of the callee, following the RFC: placeholders become
     * required parameters of the closure (positional ones first, then named ones in the order written), and `...`
     * keeps the parameters nothing else covers.
     *
     * @return array{params: ?list<FunctionLikeParameter>, bound: array<int, FunctionLikeParameter>} the closure
     *     parameters (null when the application fails), and the parameter each bound argument goes to, by offset
     */
    private static function bind(
        StatementsAnalyzer $statements_analyzer,
        PartialApplication $stmt,
        TClosure $closure,
        ?string $callee_id,
        string $callee_name,
        CodeLocation $code_location,
        bool $signature_chosen,
    ): array {
        $params = $closure->params ?? [];
        $variadic = $params !== [] && (end($params)->flags & FunctionLikeParameter::IS_VARIADIC) !== 0 ? array_pop($params) : null;
        $fixed_count = count($params);

        // a callmap function with several signatures, none of which the arguments single out (see
        // getCallMapSignature()): which one applies isn't known
        $report = $signature_chosen
            || $closure->callable_id === null
            || self::getCallMapSignatures($statements_analyzer, $closure->callable_id) === null;

        $positional_placeholders = [];
        $named_placeholders = [];
        $covered = [];
        $extra_names = [];
        $bound = [];
        $variadic_placeholder_count = 0;
        $has_variadic_placeholder = false;
        $failed = !$report;
        $suppressed = $statements_analyzer->getSuppressedIssues();

        foreach ($stmt->args as $offset => $arg) {
            if ($arg instanceof VariadicPlaceholder) {
                $has_variadic_placeholder = true;

                continue;
            }

            $is_placeholder = $arg instanceof ArgPlaceholder;

            if ($arg->name === null) {
                if ($offset < $fixed_count) {
                    $covered[$offset] = true;

                    if ($is_placeholder) {
                        $positional_placeholders[] = self::makeRequired($params[$offset]);
                    } else {
                        $bound[$offset] = $params[$offset];
                    }
                } elseif ($variadic) {
                    if ($is_placeholder) {
                        $positional_placeholders[] = self::makeRequired(
                            $variadic,
                            $variadic->name . $variadic_placeholder_count++,
                        );
                    } else {
                        $bound[$offset] = $variadic;
                    }
                } else {
                    $failed = true;

                    if ($report) {
                        IssueBuffer::maybeAdd(
                            new TooManyArguments(
                                'Too many arguments for partial application of ' . $callee_name
                                    . ' - expecting at most ' . $fixed_count,
                                $code_location,
                                $callee_id,
                            ),
                            $suppressed,
                        );
                    }

                    break;
                }

                continue;
            }

            $name = $arg->name->name;
            $param_offset = null;

            foreach ($params as $i => $param) {
                if ($param->name === $name) {
                    $param_offset = $i;
                    break;
                }
            }

            $error = null;

            if ($param_offset !== null) {
                if (isset($covered[$param_offset])) {
                    $error = 'Named parameter $' . $name . ' overwrites a previous argument or placeholder';
                } else {
                    $covered[$param_offset] = true;

                    if ($is_placeholder) {
                        $named_placeholders[] = self::makeRequired($params[$param_offset]);
                    } else {
                        $bound[$offset] = $params[$param_offset];
                    }
                }
            } elseif ($is_placeholder) {
                $error = 'Cannot use named placeholder for unknown or variadic parameter $' . $name;
            } elseif (!$variadic) {
                $error = 'Parameter $' . $name . ' does not exist on ' . $callee_name;
            } elseif (isset($extra_names[$name])) {
                $error = 'Named parameter $' . $name . ' overwrites a previous argument';
            } else {
                $extra_names[$name] = true;
                $bound[$offset] = $variadic;
            }

            if ($error !== null) {
                $failed = true;

                if ($report) {
                    IssueBuffer::maybeAdd(
                        new InvalidNamedArgument($error, $code_location, $callee_id),
                        $suppressed,
                    );
                }
            }
        }

        $closure_params = [...$positional_placeholders, ...$named_placeholders];

        foreach ($params as $offset => $param) {
            if (isset($covered[$offset])) {
                continue;
            }

            if ($has_variadic_placeholder) {
                $closure_params[] = $param;
            } elseif (($param->flags & FunctionLikeParameter::IS_OPTIONAL) === 0 && !$failed) {
                $failed = true;

                IssueBuffer::maybeAdd(
                    new TooFewArguments(
                        'Too few arguments for partial application of ' . $callee_name
                            . ' - expecting ' . $param->name . ' to be passed',
                        $code_location,
                        $callee_id,
                    ),
                    $suppressed,
                );
            }
        }

        if ($has_variadic_placeholder && $variadic) {
            $closure_params[] = $variadic;
        }

        return ['params' => $failed ? null : $closure_params, 'bound' => $bound];
    }

    /**
     * @psalm-pure
     */
    private static function makeRequired(FunctionLikeParameter $param, ?string $name = null): FunctionLikeParameter
    {
        $param = clone $param;
        $param->name = $name ?? $param->name;
        $param->setFlag(FunctionLikeParameter::IS_OPTIONAL, false);
        $param->setFlag(FunctionLikeParameter::IS_VARIADIC, false);
        $param->default_type = null;

        return $param;
    }

    /**
     * Templates of a user function, or left in the signature of the callee's first-class callable, stay unbound: the
     * closure is a plain Closure until they are inferred. A builtin's signature, as a method's, is the one its
     * first-class callable has, with its own templates expanded to their bounds
     */
    private static function hasTemplates(StatementsAnalyzer $statements_analyzer, TClosure $closure): bool
    {
        // the binding of the parameters of a generic closure would keep no templates of it
        if ($closure->templates !== null) {
            return true;
        }

        foreach ([...$closure->params ?? [], $closure] as $part) {
            $type = $part instanceof TClosure ? $part->return_type : $part->type;

            if ($type && $type->getTemplateTypes() !== []) {
                return true;
            }
        }

        if ($closure->callable_id === null
            || str_contains($closure->callable_id, '::')
            || InternalCallMapHandler::inCallMap($closure->callable_id)
        ) {
            return false;
        }

        return (bool) $statements_analyzer->codebase->functions->findStorage(
            $statements_analyzer,
            $closure->callable_id,
        )?->template_types;
    }

    /**
     * @return false|null
     */
    private static function analyzeBoundArg(
        StatementsAnalyzer $statements_analyzer,
        Arg $arg,
        ?FunctionLikeParameter $param,
        Context $context,
    ): ?bool {
        if ($param && ($param->flags & FunctionLikeParameter::BY_REF) !== 0
            && ($arg->value instanceof Variable
                || $arg->value instanceof ArrayDimFetch
                || $arg->value instanceof PropertyFetch
                || $arg->value instanceof StaticPropertyFetch)
        ) {
            return self::captureReference($statements_analyzer, $arg->value, $param, $context);
        }

        $was_inside_call = $context->inside_call;
        $context->inside_call = true;

        $result = ExpressionAnalyzer::analyze($statements_analyzer, $arg->value, $context);

        $context->inside_call = $was_inside_call;

        return $result === false ? false : null;
    }

    /**
     * The closure holds a reference to the location: PHP creates it (as null) when it is missing, and the closure may
     * write it whenever it is called. Nothing is written when the closure is created.
     *
     * @return false|null
     */
    private static function captureReference(
        StatementsAnalyzer $statements_analyzer,
        Variable|ArrayDimFetch|PropertyFetch|StaticPropertyFetch $location,
        FunctionLikeParameter $param,
        Context $context,
    ): ?bool {
        $var_id = ExpressionIdentifier::getExtendedVarId(
            $location,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($location instanceof Variable && $var_id !== null && !isset($context->vars_in_scope[$var_id])) {
            $current_type = Type::getNull();
        } else {
            // read like an ordinary by-reference argument: a missing offset is created, not an empty access
            $was_inside_by_ref_offset = $context->inside_by_ref_offset;
            $context->inside_by_ref_offset = $location instanceof ArrayDimFetch;

            $result = ExpressionAnalyzer::analyze($statements_analyzer, $location, $context);

            $context->inside_by_ref_offset = $was_inside_by_ref_offset;

            if ($result === false) {
                return false;
            }

            $current_type = $statements_analyzer->node_data->getType($location) ?? Type::getMixed();
        }

        $param_type = $param->type ?? Type::getMixed();
        // what any later call of the closure may leave in it, whatever it is called with
        $out_type = TypeExpander::expandUnion(
            $statements_analyzer->codebase,
            $param->details?->out_type ?? $param_type,
            null,
            null,
            null,
            true,
            true,
            false,
            false,
            true,
        );
        $type = Type::combineUnionTypes($current_type, $out_type);

        $root = $location;

        while ($root instanceof ArrayDimFetch) {
            $root = $root->var;
        }

        // PHP refuses a reference to a readonly property or to an item of one
        if ($root instanceof PropertyFetch
            && ($prop_name = InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $root)) !== null
            && ($object_type = $statements_analyzer->node_data->getType($root->var)) !== null
        ) {
            foreach (InstancePropertyFetchAnalyzer::getObjects($object_type) as $object) {
                $property_id = $object->value . '::$' . $prop_name;
                $declaring_class_storage = ArgumentsAnalyzer::getDeclaringClassStorage(
                    $statements_analyzer,
                    $property_id,
                    $prop_name,
                );

                if ($declaring_class_storage !== null) {
                    InstancePropertyAssignmentAnalyzer::checkReadonlyPropertyWrite(
                        $statements_analyzer,
                        $root,
                        $property_id,
                        $declaring_class_storage->properties[$prop_name],
                        $declaring_class_storage,
                        $context,
                        $object_type->reference_free && $object_type->allow_mutations,
                        true,
                    );
                }
            }
        }

        if ($root instanceof StaticPropertyFetch) {
            StaticPropertyAssignmentAnalyzer::addAssignedTypeToAliases(
                $statements_analyzer,
                $root,
                $context,
                $root === $location ? $type : Type::getMixed(),
                is_written_later: true,
            );
        }

        if ($location instanceof Variable) {
            AssignmentAnalyzer::assignByRefParam($statements_analyzer, $location, $param_type, $type, $context, false);
        } elseif ($location instanceof ArrayDimFetch) {
            // PHP creates a missing item, but a property holding the array is not assigned
            $node_data = $statements_analyzer->node_data;
            $operands = ArrayAssignmentAnalyzer::getOperands($location);
            $node_data->markEvaluated($operands);

            try {
                $updated = ArrayAssignmentAnalyzer::updateArrayType(
                    $statements_analyzer,
                    $location,
                    null,
                    $type,
                    $context,
                    false,
                    true,
                );
            } finally {
                $node_data->unmarkEvaluated($operands);
            }

            if ($updated === false) {
                return false;
            }
        } elseif ($var_id !== null) {
            // taking a reference to a property does not assign it, but a call of the closure may
            $context->forgetPropertyDescendents($var_id);

            if ($location instanceof PropertyFetch) {
                InstancePropertyAssignmentAnalyzer::addAssignedTypeToPossibleAliases(
                    $statements_analyzer,
                    $context,
                    $var_id,
                    null,
                    $type,
                    true,
                );
            }

            $context->vars_in_scope[$var_id] = $type;
        }

        // each call of the closure passes the location by reference: the callee may read it
        AssignmentAnalyzer::markReferencedLocationAsUsed($statements_analyzer, $root, $context);

        return null;
    }
}
