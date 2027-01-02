<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use InvalidArgumentException;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayCreationInfo;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ConcatAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeChainState;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\DatabaseTaints;
use Psalm\Internal\Codebase\DecodingCalls;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\InternalTaintSourceMap;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Codebase\NosqlEqualityOperand;
use Psalm\Internal\Codebase\ShellCommandTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\NodeCleanerVisitor;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayMapReturnTypeProvider;
use Psalm\Internal\Stubs\Generator\StubsGenerator;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\LeafTypes;
use Psalm\Internal\Type\PatternCharacters;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateLowerBoundInference;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\ClasslikeReplacer;
use Psalm\Internal\TypeVisitor\ContainsTypeVariableVisitor;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\InvalidNamedArgument;
use Psalm\Issue\InvalidPassByReference;
use Psalm\Issue\PossiblyUndefinedVariable;
use Psalm\Issue\TooFewArguments;
use Psalm\Issue\TooManyArguments;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualPipeValue;
use Psalm\Node\VirtualArg;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_filter;
use function array_find_key;
use function array_intersect_key;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_search;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function dirname;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function ksort;
use function max;
use function min;
use function preg_match;
use function reset;
use function spl_object_id;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function substr;

use const ARRAY_FILTER_USE_KEY;
use const PHP_INT_MAX;

/**
 * @internal
 */
final class ArgumentsAnalyzer
{
    /** The methods creating a lazy ghost from their `$initializer` */
    private const LAZY_GHOST_METHODS = [
        'reflectionclass::newlazyghost' => true,
        'reflectionclass::resetaslazyghost' => true,
        'reflectionobject::newlazyghost' => true,
        'reflectionobject::resetaslazyghost' => true,
        'reflectionenum::newlazyghost' => true,
        'reflectionenum::resetaslazyghost' => true,
    ];

    /** The native functions and methods whose variadic parameter collects named arguments */
    private const NATIVE_VARIADICS_WITH_NAMED_ARGS = [
        'call_user_func' => true,
        'closure::call' => true,
        'fiber::start' => true,
        'reflectionclass::newinstance' => true,
        'reflectionenum::newinstance' => true,
        'reflectionfunction::invoke' => true,
        'reflectionmethod::invoke' => true,
        'reflectionobject::newinstance' => true,
    ];

    /** The by-reference argument is typed by the function's own handling, not with the parameter's out type */
    private const BY_REF_OWN_OUT_TYPE = 1;

    /** The by-reference array is analysed even when not set, and the first argument is handled as an array */
    private const BY_REF_ARRAY_FUNCTION = 2;

    /** The functions whose by-reference arguments get their own handling */
    private const SPECIAL_BY_REF_FUNCTIONS = [
        'ksort' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'asort' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'krsort' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'arsort' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'natcasesort' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'natsort' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'reset' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'end' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'next' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'prev' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'array_pop' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'array_shift' => self::BY_REF_OWN_OUT_TYPE | self::BY_REF_ARRAY_FUNCTION,
        'extract' => self::BY_REF_ARRAY_FUNCTION,
        'array_push' => self::BY_REF_OWN_OUT_TYPE,
        'array_unshift' => self::BY_REF_OWN_OUT_TYPE,
        'array_splice' => self::BY_REF_OWN_OUT_TYPE,
        'FFI::memcmp' => self::BY_REF_OWN_OUT_TYPE,
        'FFI::cast' => self::BY_REF_OWN_OUT_TYPE,
    ];

    /**
     * The internal functions whose by-reference arguments are passed by value when they aren't variables
     * (`ZEND_SEND_PREFER_REF`)
     */
    private const PREFER_REF_FUNCTIONS = [
        'extract' => true,
        'array_multisort' => true,
    ];

    /**
     * @see self::getByRefFlowInputs()
     * @var array<lowercase-string, array<string, array<int|string, string>>>|null
     */
    private static ?array $by_ref_flow_map = null;

    public const ARRAY_FILTERLIKE = [
        'array_filter',
        'array_find',
        'array_find_key',
        'array_any',
        'array_all',
    ];

    /**
     * The array_diff() and array_intersect() variants comparing keys or values with a callback
     */
    public const ARRAY_USER_COMPARE = [
        'array_diff_uassoc',
        'array_diff_ukey',
        'array_intersect_uassoc',
        'array_intersect_ukey',
        'array_udiff',
        'array_udiff_assoc',
        'array_udiff_uassoc',
        'array_uintersect',
        'array_uintersect_assoc',
        'array_uintersect_uassoc',
    ];

    /**
     * Since PHP 8.1 `$GLOBALS` is read-only as a whole: passing it by reference throws an Error, and appending to it
     * doesn't compile
     */
    private static function checkGlobalsByReference(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $arg_value,
        int $argument_offset,
        ?string $method_id,
    ): void {
        AssignmentAnalyzer::checkGlobalsWrite($statements_analyzer, $arg_value, null);

        if ($statements_analyzer->codebase->analysis_php_version_id >= 8_01_00
            && AssignmentAnalyzer::isGlobals($arg_value)
            && !isset(self::PREFER_REF_FUNCTIONS[strtolower((string) $method_id)])
        ) {
            IssueBuffer::maybeAdd(
                new InvalidPassByReference(
                    'Parameter ' . ($argument_offset + 1) . ($method_id !== null ? ' of ' . $method_id : '')
                        . ' is passed by reference, which $GLOBALS can\'t be since PHP 8.1',
                    new CodeLocation($statements_analyzer, $arg_value),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * @param   list<PhpParser\Node\Arg>          $args
     * @param   array<int, FunctionLikeParameter>|null  $function_params
     * @return  false|null
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        ?array $function_params,
        ?string $method_id,
        Context $context,
        ?TemplateResult $template_result = null,
    ): ?bool {
        self::markPropertiesGivenByReference($args, $function_params);

        // what is negated is the call, not what its arguments are made of: a `class_exists()` in an argument of a
        // negated call checks the class where the argument is evaluated
        $was_inside_negation = $context->inside_negation;
        $context->inside_negation = false;

        // assert() reconciles its own argument, not the arguments of another call inside it
        $was_inside_assert = $context->inside_assert;
        $context->inside_assert = $was_inside_assert && $method_id !== null && strtolower($method_id) === 'assert';

        $union_receiver_assertions = UnionReceiverAssertions::forArguments($args, $context);
        $union_receiver_assertions?->startArguments($statements_analyzer);

        try {
            $result = self::analyzeArguments(
                $statements_analyzer,
                $args,
                $function_params,
                $method_id,
                $context,
                $template_result,
            );
        } finally {
            $context->inside_negation = $was_inside_negation;
            $context->inside_assert = $was_inside_assert;
            $union_receiver_assertions?->endArguments($statements_analyzer);
        }

        // the callee may call a callable it is given, which may write properties of its object or of what a closure
        // captured, and what the closure captured by reference
        $in_call_map = ($context->references_in_scope !== [] || $context->references_possibly_bound_to !== [])
            && $method_id !== null
            && !str_contains($method_id, '::')
            && InternalCallMapHandler::inCallMap($method_id);

        foreach ($args as $argument_offset => $arg) {
            // what a by-reference parameter leaves in the argument is its type, which the callee can't widen
            $param = $function_params !== null
                ? self::getParamOfArg($function_params, $arg, $argument_offset)
                : null;

            if (!$in_call_map
                && !($param && $param->by_ref)
                && !self::isReflectionReferenceArray($method_id, $arg, $argument_offset)
            ) {
                CallAnalyzer::forgetVarsBoundByReferenceInto($statements_analyzer, $context, $arg->value);
            }

            if (!self::isBuiltinOnlyReadingCallable($method_id, $param)) {
                CallAnalyzer::forgetPropertiesWrittenByCallable($statements_analyzer, $context, $arg->value);
            }

            $written_var_ids = ClosureAnalyzer::analyzeVarIdsWrittenByCall(
                $statements_analyzer,
                $context,
                $arg->value,
            );

            ClosureAnalyzer::addTypesWrittenByCall($statements_analyzer, $context, $arg->value, $written_var_ids);

            foreach ($written_var_ids as $var_id => $_) {
                $context->releaseKeysBoundToList($var_id);
                $context->removeVarFromConflictingClauses(
                    $var_id,
                    $context->vars_in_scope[$var_id] ?? null,
                    $statements_analyzer,
                );
            }
        }

        return $result;
    }

    /**
     * @return bool|null false when the analysis failed, true when the argument is analysed, null when it is a value
     *                   that is not a variable and is analysed as any argument
     */
    private static function analyzeByRefArgument(
        StatementsAnalyzer $statements_analyzer,
        ?string $method_id,
        int $argument_offset,
        PhpParser\Node\Arg $arg,
        Context $context,
    ): ?bool {
        AssignmentAnalyzer::checkConstantObjectWrite($statements_analyzer, $arg->value);
        self::checkGlobalsByReference($statements_analyzer, $arg->value, $argument_offset, $method_id);

        if (self::isNeverPassedByReference($arg->value)) {
            return null;
        }

        return self::handleByRefFunctionArg(
            $statements_analyzer,
            $method_id,
            $argument_offset,
            $arg,
            $context,
        ) !== false;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isReflectionReferenceArray(
        ?string $method_id,
        PhpParser\Node\Arg $arg,
        int $argument_offset,
    ): bool {
        return $method_id !== null
            && strtolower($method_id) === 'reflectionreference::fromarrayelement'
            && ($arg->name ? $arg->name->name === 'array' : $argument_offset === 0);
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter>|null $function_params
     */
    private static function markPropertiesGivenByReference(array $args, ?array $function_params): void
    {
        foreach ($args as $argument_offset => $arg) {
            if (!$arg->value instanceof PhpParser\Node\Expr\PropertyFetch) {
                continue;
            }

            $param = $function_params !== null && !$arg->unpack
                ? self::getParamOfArg($function_params, $arg, $argument_offset)
                : null;
            $takes_null = $param?->by_ref === true
                && ($param->type === null || NullsafeChainState::canBeNull($param->type))
                && ($param->signature_type === null || NullsafeChainState::canBeNull($param->signature_type));

            // another analysis of the call, as for another class using the trait, may call another method
            if ($arg->value->getAttribute(InstancePropertyFetchAnalyzer::REFERENCE_TO_NULL_ATTRIBUTE, false)
                !== $takes_null
            ) {
                $arg->value->setAttribute(InstancePropertyFetchAnalyzer::REFERENCE_TO_NULL_ATTRIBUTE, $takes_null);
            }
        }
    }

    private static function markArgumentExpression(
        StatementsAnalyzer $statements_analyzer,
        ?string $method_id,
        int $argument_offset,
        Context $context,
        ?TemplateResult $template_result,
        PhpParser\Node\Arg $arg,
        ?FunctionLikeParameter $param,
    ): void {
        if ($arg->value instanceof PhpParser\Node\Expr\Closure
            || $arg->value instanceof PhpParser\Node\Expr\ArrowFunction
        ) {
            if ($param && $param->closure_this_type) {
                self::applyParamClosureThisHint(
                    $statements_analyzer,
                    $method_id,
                    $context,
                    $template_result ?? new TemplateResult([], []),
                    $arg,
                    $param,
                );
            }

            // another analysis of the call, as for another class using the trait, may call another method
            $is_lazy_ghost_initializer = $param?->name === 'initializer'
                && isset(self::LAZY_GHOST_METHODS[strtolower((string) $method_id)]);

            if ($arg->value->getAttribute(ClosureAnalyzer::LAZY_GHOST_INITIALIZER_ATTRIBUTE, false)
                !== $is_lazy_ghost_initializer
            ) {
                $arg->value->setAttribute(
                    ClosureAnalyzer::LAZY_GHOST_INITIALIZER_ATTRIBUTE,
                    $is_lazy_ghost_initializer,
                );
            }
        }

        if (($arg->value instanceof PhpParser\Node\Expr\MethodCall
                || $arg->value instanceof PhpParser\Node\Expr\StaticCall)
            && $arg->value->isFirstClassCallable()
            && $method_id === 'array_map'
            && $argument_offset === 0
        ) {
            $arg->value->setAttribute(MethodCallReturnTypeFetcher::CALL_ARGUMENT_ATTRIBUTE, true);
        }

        if ($arg->value instanceof PhpParser\Node\Expr\Array_
            && $method_id !== null
            && ShellCommandTaints::runsCommand($method_id)
            && ($arg->name ? $arg->name->name === 'command' : $argument_offset === 0)
        ) {
            $arg->value->setAttribute(ShellCommandTaints::COMMAND_ATTRIBUTE, true);
        }

        if ($arg->value instanceof PhpParser\Node\Expr\Array_) {
            $is_read_only = self::isReflectionReferenceArray($method_id, $arg, $argument_offset);

            if ($arg->value->getAttribute(ArrayAnalyzer::READ_ONLY_REF_ARRAY_ATTRIBUTE, false) !== $is_read_only) {
                $arg->value->setAttribute(ArrayAnalyzer::READ_ONLY_REF_ARRAY_ATTRIBUTE, $is_read_only);
            }
        }
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter>|null $function_params
     * @return bool|null false when the analysis failed, null when it is done, true when the function is not one that
     *                   modifies an array by what the further arguments hold
     */
    private static function analyzeArrayModifyingFunction(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        ?array $function_params,
        ?string $method_id,
        Context $context,
    ): ?bool {
        if ($function_params === null
            || $function_params === []
            || count($args) < 2
            || !in_array($method_id, ['array_push', 'array_unshift', 'array_splice'], true)
        ) {
            return true;
        }

        AssignmentAnalyzer::checkConstantObjectWrite($statements_analyzer, $args[0]->value);
        self::checkGlobalsByReference($statements_analyzer, $args[0]->value, 0, $method_id);

        $was_inside_call = $context->inside_call;

        try {
            return $method_id === 'array_splice'
                ? ArrayFunctionArgumentsAnalyzer::handleSplice($statements_analyzer, $args, $context)
                : ArrayFunctionArgumentsAnalyzer::handleAddition($statements_analyzer, $args, $context, $method_id);
        } finally {
            $context->inside_call = $was_inside_call;
        }
    }

    /**
     * Whether the argument is an expression that is not a variable, so that it is not passed by reference
     *
     * @psalm-pure
     */
    private static function isNeverPassedByReference(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Expr\Closure
            || $expr instanceof PhpParser\Node\Expr\ConstFetch
            || $expr instanceof PhpParser\Node\Expr\ClassConstFetch
            || $expr instanceof PhpParser\Node\Expr\FuncCall
            || $expr instanceof PhpParser\Node\Expr\MethodCall
            || $expr instanceof PhpParser\Node\Expr\StaticCall
            || $expr instanceof PhpParser\Node\Expr\New_
            || $expr instanceof PhpParser\Node\Expr\Assign
            || $expr instanceof PhpParser\Node\Expr\Array_
            || $expr instanceof PhpParser\Node\Expr\Ternary
            || $expr instanceof PhpParser\Node\Expr\BinaryOp
            || $expr instanceof VirtualPipeValue;
    }

    /**
     * PhpParser attaches the docblock in front of an argument to the argument, the expression is analysed. Only the
     * docblocks that suppress issues are passed.
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function passArgumentDocblocksToTheirExpressions(array $args): void
    {
        foreach ($args as $arg) {
            $arg_docblock = $arg->getDocComment();

            if ($arg_docblock !== null && str_contains($arg_docblock->getText(), 'psalm-suppress')) {
                $arg->value->setAttribute(ExpressionAnalyzer::ARGUMENT_DOCBLOCK_ATTRIBUTE, $arg_docblock);
                ExpressionAnalyzer::$has_argument_docblocks = true;
            }
        }
    }

    /**
     * @param   list<PhpParser\Node\Arg>          $args
     * @param   array<int, FunctionLikeParameter>|null  $function_params
     * @return  false|null
     */
    private static function analyzeArguments(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        ?array $function_params,
        ?string $method_id,
        Context $context,
        ?TemplateResult $template_result = null,
    ): ?bool {
        self::passArgumentDocblocksToTheirExpressions($args);

        // false when the analysis failed, null when an array modifying function is analysed, else true
        $analyzed_as_array_modifier = self::analyzeArrayModifyingFunction(
            $statements_analyzer,
            $args,
            $function_params,
            $method_id,
            $context,
        );

        if ($analyzed_as_array_modifier !== true) {
            return $analyzed_as_array_modifier;
        }

        if ($method_id === 'array_map') {
            $args = array_reverse($args, true);
        } elseif ($function_params !== null
            && $template_result !== null
            && ($template_result->template_types !== [] || $template_result->constructed_class !== null)
        ) {
            $args = self::withClosuresAfterTheArgumentsBindingTheirParams(
                $statements_analyzer,
                $context,
                $args,
                $function_params,
                $template_result,
            );
        }

        foreach ($args as $argument_offset => $arg) {
            if ($arg->value instanceof PhpParser\Node\Expr\Closure
                || $arg->value instanceof PhpParser\Node\Expr\ArrowFunction
            ) {
                // The node may be re-analyzed for another callable target.
                $arg->value->setAttribute('psalm-closure-this-type', null);
            }

            if ($function_params === null) {
                if ($arg->value instanceof PhpParser\Node\Expr\Array_ && $statements_analyzer->taint_flow_graph) {
                    NosqlEqualityOperand::markArgument(
                        $statements_analyzer->codebase,
                        $method_id,
                        null,
                        null,
                        $arg->value,
                    );
                }

                if (self::evaluateArbitraryParam(
                    $statements_analyzer,
                    $arg,
                    $context,
                ) === false) {
                    return false;
                }

                continue;
            }

            $param = self::getParamOfArg($function_params, $arg, $argument_offset);

            // the operands of the `$eq` of the fields of a MongoDB filter literal
            if ($arg->value instanceof PhpParser\Node\Expr\Array_ && $statements_analyzer->taint_flow_graph) {
                NosqlEqualityOperand::markArgument(
                    $statements_analyzer->codebase,
                    $method_id,
                    $function_params,
                    $param,
                    $arg->value,
                );
            }

            if ($param && $param->by_ref) {
                $by_ref_result = self::analyzeByRefArgument(
                    $statements_analyzer,
                    $method_id,
                    $argument_offset,
                    $arg,
                    $context,
                );

                if ($by_ref_result === false) {
                    return false;
                }

                if ($by_ref_result === true) {
                    self::bindTemplatesOfArgument(
                        $statements_analyzer,
                        $context,
                        $args,
                        $function_params,
                        $argument_offset,
                        $template_result,
                    );

                    continue;
                }
            }

            $toggled_class_exists = false;

            if (in_array($method_id, ['class_exists', 'interface_exists', 'enum_exists', 'trait_exists'], true)
                && $param !== null
                && $param === ($function_params[0] ?? null)
                && !$context->inside_class_exists
            ) {
                $context->inside_class_exists = true;
                $toggled_class_exists = true;
            }

            $high_order_template_result = null;
            $closure_template_result = null;
            $high_order_callable_info = $param
                ? HighOrderFunctionArgHandler::getCallableArgInfo($context, $arg->value, $statements_analyzer, $param)
                : null;

            if ($param && $high_order_callable_info) {
                $high_order_template_result = HighOrderFunctionArgHandler::remapLowerBounds(
                    $statements_analyzer,
                    $template_result ?? new TemplateResult([], []),
                    $high_order_callable_info,
                    $param->type ?? Type::getMixed(),
                );
            } elseif ($param) {
                $closure_template_result = self::typeClosureArg(
                    $statements_analyzer,
                    $args,
                    $function_params,
                    $method_id,
                    $context,
                    $template_result,
                    $argument_offset,
                    $arg,
                    $param,
                );
            }

            self::markArgumentExpression(
                $statements_analyzer,
                $method_id,
                $argument_offset,
                $context,
                $template_result,
                $arg,
                $param,
            );

            if (self::analyzeArgumentValue(
                $statements_analyzer,
                $args,
                $function_params,
                $method_id,
                $context,
                $argument_offset,
                $arg,
                $param,
                $closure_template_result,
                $high_order_callable_info?->is_analysed_alone ? null : $high_order_template_result,
            ) === false) {
                return false;
            }

            if ($high_order_callable_info && $high_order_template_result) {
                HighOrderFunctionArgHandler::enhanceCallableArgType(
                    $context,
                    $arg->value,
                    $statements_analyzer,
                    $high_order_callable_info,
                    $high_order_template_result,
                );
            }

            if (($argument_offset === 0 && in_array($method_id, self::ARRAY_FILTERLIKE, true) && count($args) === 2)
                || ($argument_offset > 0 && $method_id === 'array_map' && count($args) >= 2)
            ) {
                self::handleArrayMapFilterArrayArg(
                    $statements_analyzer,
                    $method_id,
                    $argument_offset,
                    $arg,
                    $context,
                    $template_result,
                );
            }

            self::bindTemplatesOfArgument(
                $statements_analyzer,
                $context,
                $args,
                $function_params,
                $argument_offset,
                $template_result,
            );

            if ($toggled_class_exists) {
                $context->inside_class_exists = false;
            }
        }

        return null;
    }

    /**
     * Binds the templates of the callee by an analysed argument
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     */
    private static function bindTemplatesOfArgument(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
        array $function_params,
        int $argument_offset,
        ?TemplateResult $template_result,
    ): void {
        // only the callee's templates get bounds: the bindings of the receiver's class are read, not filled
        if ($template_result === null || $template_result->template_types === []) {
            return;
        }

        $arg = $args[$argument_offset];
        $arg_type = $statements_analyzer->node_data->getType($arg->value);

        $param = $arg->unpack ? null : self::getParamOfArg($function_params, $arg, $argument_offset);

        if ($param?->by_ref) {
            if ($arg_type === null && $arg->value instanceof PhpParser\Node\Expr\Variable) {
                // a variable that is not defined yet is null in the function
                $arg_type = Type::getNull();
            }

            $arg_type = self::withoutNullOfOutputParam($param, $arg_type);
        }

        if ($arg_type === null) {
            return;
        }

        foreach (self::getTypesPassedToParams(
            $statements_analyzer,
            $args,
            $function_params,
            $argument_offset,
            $arg_type,
        ) as $param_offset => [$param_type, $passed_type, $by_ref]) {
            $default_type = $arg->unpack
                ? self::getDefaultLeftByUnpackedArg(
                    $statements_analyzer,
                    $args,
                    $function_params,
                    $argument_offset,
                    $param_offset,
                )
                : null;

            foreach ($default_type ? [$passed_type, $default_type] : [$passed_type] as $type) {
                TemplateStandinTypeReplacer::fillTemplateResult(
                    $param_type,
                    $template_result,
                    $statements_analyzer->codebase,
                    $statements_analyzer,
                    $type,
                    $argument_offset,
                    $context->self,
                    $context->calling_method_id ?: $context->calling_function_id,
                    by_ref: $by_ref,
                );
            }
        }
    }

    /**
     * What an output parameter (`T|null &$result`) is given, for binding its templates: the null it holds before the
     * call is no value of them. Null when nothing is left.
     *
     * @psalm-capabilities read-props
     */
    private static function withoutNullOfOutputParam(FunctionLikeParameter $param, ?Union $arg_type): ?Union
    {
        if (!isset($arg_type?->getAtomicTypes()['null'], $param->type?->getAtomicTypes()['null'])) {
            return $arg_type;
        }

        if ($arg_type->isNull()) {
            return null;
        }

        $builder = $arg_type->getBuilder();
        $builder->removeType('null');

        return $builder->freeze();
    }

    /**
     * The default a parameter keeps when the unpacked argument that may pass it holds too few values
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     */
    private static function getDefaultLeftByUnpackedArg(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $function_params,
        int $argument_offset,
        int $param_offset,
    ): ?Union {
        $param = $function_params[$param_offset] ?? null;

        if (!$param || !$param->is_optional || $param->is_variadic) {
            return null;
        }

        $node_data = $statements_analyzer->node_data;
        $args_so_far = array_filter(
            $args,
            static fn(int $offset): bool => $offset <= $argument_offset,
            ARRAY_FILTER_USE_KEY,
        );

        if (self::getLeastArgCount($args_so_far, $node_data) > $param_offset) {
            return null;
        }

        $arg_atomics = $node_data->getType($args[$argument_offset]->value)?->getAtomicTypes() ?? [];

        if (array_all(
            $arg_atomics,
            static fn(Atomic $atomic): bool => $atomic instanceof TKeyedArray
                && ($atomic->properties[$param->name] ?? null)?->possibly_undefined === false,
        )) {
            return null;
        }

        $default_type = $param->resolveDefaultType($statements_analyzer->codebase->classlikes, $statements_analyzer);

        // a default that is one of the own atomic types of the parameter (`null` for `T|null`) is no value of the
        // template the unpacked argument binds
        return $default_type?->isSingleAtomic()
            && $param->type?->isSingleAtomic() === false
            && isset($param->type->getAtomicTypes()[$default_type->getSingleAtomic()->getKey()])
            ? null
            : $default_type;
    }

    private static function handleArrayMapFilterArrayArg(
        StatementsAnalyzer $statements_analyzer,
        string $method_id,
        int $argument_offset,
        PhpParser\Node\Arg $arg,
        Context $context,
        ?TemplateResult &$template_result,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $template_types = ['ArrayValue' . $argument_offset => [$method_id => Type::getMixed()]];

        // array_find(), array_find_key(), array_any() and array_all() also pass the key to the callback
        $key_type = Type::getArrayKey();
        if ($method_id !== 'array_map' && $method_id !== 'array_filter') {
            $template_types['ArrayKey' . $argument_offset] = [$method_id => Type::getArrayKey()];
            $key_type = new Union([
                new TTemplateParam(
                    'ArrayKey' . $argument_offset,
                    Type::getArrayKey(),
                    $method_id,
                ),
            ]);
        }

        $replace_template_result = new TemplateResult(
            $template_types,
            [],
        );

        $existing_type = $statements_analyzer->node_data->getType($arg->value);

        TemplateStandinTypeReplacer::fillTemplateResult(
            new Union([
                new TArray([
                    $key_type,
                    new Union([
                        new TTemplateParam(
                            'ArrayValue' . $argument_offset,
                            Type::getMixed(),
                            $method_id,
                        ),
                    ]),
                ]),
            ]),
            $replace_template_result,
            $codebase,
            $statements_analyzer,
            $existing_type,
            $argument_offset,
            $context->self,
            $context->calling_method_id ?: $context->calling_function_id,
        );

        if ($replace_template_result->lower_bounds) {
            if (!$template_result) {
                $template_result = new TemplateResult([], []);
            }

            $template_result->lower_bounds += $replace_template_result->lower_bounds;
        }
    }

    /**
     * @psalm-pure
     */
    private static function getTemplatedCallableParam(string $template_name, string $method_id): FunctionLikeParameter
    {
        $type = new Union([
            new TTemplateParam(
                $template_name,
                Type::getMixed(),
                $method_id,
            ),
        ]);

        return new FunctionLikeParameter('function', false, $type, $type);
    }

    /**
     * What a sealed unpacked shape can pass: the parameters named by its string keys, and as many parameters as it has
     * elements before them. Null for what is not known. The last part tells whether none of these elements may be
     * missing, so that what follows them starts at the parameter after the last one.
     *
     * @return array{list<string>|null, int|null, bool}
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getUnpackedShape(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Arg $arg): array
    {
        $unpacked_atomic = self::getSealedUnpackedShape(
            $statements_analyzer->codebase,
            $statements_analyzer->node_data->getType($arg->value),
        );

        if (!$unpacked_atomic) {
            return [null, null, false];
        }

        $values = self::getPassedValues($unpacked_atomic);

        if ($values !== null) {
            return [
                null,
                count($values),
                array_all($values, static fn(Union $value): bool => !$value->possibly_undefined),
            ];
        }

        $names = [];
        $positional_count = 0;
        $count_is_exact = true;

        foreach ($unpacked_atomic->properties as $key => $property) {
            if (is_string($key)) {
                $names[] = $key;
            } elseif ($names === []) {
                $positional_count++;
                $count_is_exact = $count_is_exact && !$property->possibly_undefined;
            } else {
                // PHP throws for a positional argument after a named one
                return [null, null, false];
            }
        }

        return $names === [] ? [null, null, false] : [$names, $positional_count, $count_is_exact];
    }

    /**
     * The parameters an unpacked argument may pass, by offset
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @param int $param_offset the parameter it starts at
     * @param bool $param_offset_known whether no unpacked argument of unknown length comes before it
     * @param list<string>|null $unpacked_names see getUnpackedShape()
     * @param int|null $unpacked_count see getUnpackedShape()
     * @return array<int, FunctionLikeParameter>
     * @psalm-capabilities read-props
     */
    private static function getParamsOfUnpackedArg(
        array $args,
        array $function_params,
        int $param_offset,
        bool $param_offset_known,
        ?array $unpacked_names,
        ?int $unpacked_count,
    ): array {
        $params = [];

        // the arguments before may pass fewer values than this offset counts
        if (!$param_offset_known) {
            foreach (array_slice($function_params, 0, $param_offset, true) as $i => $function_param) {
                if (!$function_param->is_variadic && in_array($function_param->name, $unpacked_names ?? [], true)) {
                    $params[$i] = $function_param;
                }
            }
        }

        $function_param_count = count($function_params);

        if ($function_param_count > $param_offset) {
            for ($i = $param_offset; $i < $function_param_count; $i++) {
                if (!$function_params[$i]->is_variadic
                    && $unpacked_count !== null
                    && $i >= $param_offset + $unpacked_count
                    && !in_array($function_params[$i]->name, $unpacked_names ?? [], true)
                ) {
                    continue;
                }

                // a parameter passed by name cannot also receive an unpacked value, but a named argument
                // for the variadic parameter is collected next to the unpacked ones
                if (!$function_params[$i]->is_variadic && array_any(
                    $args,
                    static fn(PhpParser\Node\Arg $named_arg): bool => $named_arg->name !== null
                        && $named_arg->name->name === $function_params[$i]->name,
                )) {
                    continue;
                }

                $params[$i] = $function_params[$i];
            }
        } elseif ($function_param_count > 0 && $function_params[$function_param_count - 1]->is_variadic) {
            // what the arguments before consumed already is every parameter: the rest goes to the variadic
            $params[$param_offset] = $function_params[$function_param_count - 1];
        }

        return $params;
    }

    /**
     * The types of the parameters an argument gives a value, each with the type it gives and whether the parameter is
     * by reference: an unpacked one may pass several
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @return array<int, array{Union, Union, bool}> by the offset of the parameter
     */
    public static function getTypesPassedToParams(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $function_params,
        int $argument_offset,
        Union $arg_type,
    ): array {
        if (!$args[$argument_offset]->unpack) {
            $offset = self::getParamOffsetOfArg($function_params, $args[$argument_offset], $argument_offset);

            if ($offset === null) {
                return [];
            }

            $param = $function_params[$offset];

            return $param->type ? [$offset => [$param->type, $arg_type, $param->by_ref]] : [];
        }

        $param_offset = 0;
        $param_offset_known = true;

        for ($i = 0; $i < $argument_offset; $i++) {
            if ($args[$i]->unpack) {
                [, $count, $count_is_exact] = self::getUnpackedShape($statements_analyzer, $args[$i]);
                $param_offset += $count ?? 0;
                $param_offset_known = $param_offset_known && $count !== null && $count_is_exact;
            } else {
                $param_offset++;
            }
        }

        [$unpacked_names, $unpacked_count] = self::getUnpackedShape($statements_analyzer, $args[$argument_offset]);
        $unpacked_type = ArrayAnalyzer::getUnpackedType($statements_analyzer->codebase, $arg_type);
        $types = [];

        foreach (self::getParamsOfUnpackedArg(
            $args,
            $function_params,
            $param_offset,
            $param_offset_known,
            $unpacked_names,
            $unpacked_count,
        ) as $offset => $function_param) {
            if ($function_param->type) {
                $types[$offset] = [$function_param->type, ArgumentAnalyzer::getUnpackedTemplateArgType(
                    $statements_analyzer,
                    $function_param,
                    $unpacked_type,
                    $offset - $param_offset,
                    $function_params,
                    $param_offset_known,
                ), $function_param->by_ref];
            }
        }

        return $types;
    }

    /**
     * The values a sealed unpacked list, or a shape with only definite integer keys, passes as arguments, in order. A
     * value of a list may be possibly undefined. Null for what is not known.
     *
     * @return list<Union>|null
     * @psalm-capabilities read-props|write-this-props
     */
    public static function getUnpackedValues(Codebase $codebase, ?Union $unpacked_type): ?array
    {
        $unpacked_atomic = self::getSealedUnpackedShape($codebase, $unpacked_type);

        return $unpacked_atomic ? self::getPassedValues($unpacked_atomic) : null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getSealedUnpackedShape(Codebase $codebase, ?Union $unpacked_type): ?TKeyedArray
    {
        if ($unpacked_type) {
            $unpacked_type = ArrayAnalyzer::getUnpackedType($codebase, $unpacked_type);
        }

        if (!$unpacked_type
            || !$unpacked_type->isSingleAtomic()
            || !($unpacked_atomic = $unpacked_type->getSingleAtomic()) instanceof TKeyedArray
            || $unpacked_atomic->fallback_params !== null
        ) {
            return null;
        }

        return $unpacked_atomic;
    }

    /**
     * @return list<Union>|null
     * @psalm-pure
     */
    private static function getPassedValues(TKeyedArray $unpacked_atomic): ?array
    {
        if ($unpacked_atomic->is_list) {
            return array_values($unpacked_atomic->properties);
        }

        // integer keys that are not a list's pass as many arguments as there are keys, in the order of the shape
        if (array_all(array_keys($unpacked_atomic->properties), static fn(int|string $key): bool => is_int($key))
            && array_all(
                $unpacked_atomic->properties,
                static fn(Union $property): bool => !$property->possibly_undefined,
            )
        ) {
            return array_values($unpacked_atomic->properties);
        }

        return null;
    }

    /**
     * How many arguments an unpacked sealed shape passes by position: its integer keys, if it surely has them. Null
     * for what is not known.
     *
     * @psalm-capabilities read-props
     */
    private static function getUnpackedPositionalCount(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $arg,
    ): ?int {
        $unpacked_type = $statements_analyzer->node_data->getType($arg->value);

        if (!$unpacked_type
            || !$unpacked_type->isSingle()
            || !($unpacked_atomic = $unpacked_type->getSingleAtomic()) instanceof TKeyedArray
            || $unpacked_atomic->fallback_params !== null
        ) {
            return null;
        }

        $count = 0;

        foreach ($unpacked_atomic->properties as $key => $property) {
            if (is_int($key)) {
                if ($property->possibly_undefined) {
                    return null;
                }

                $count++;
            }
        }

        return $count;
    }

    /**
     * The parameter an argument is passed to, see getParamOffsetOfArg()
     *
     * @param array<int, FunctionLikeParameter> $function_params
     * @psalm-capabilities read-props
     */
    public static function getParamOfArg(
        array $function_params,
        PhpParser\Node\Arg $arg,
        int $argument_offset,
    ): ?FunctionLikeParameter {
        $param_offset = self::getParamOffsetOfArg($function_params, $arg, $argument_offset);

        return $param_offset === null ? null : $function_params[$param_offset];
    }

    /**
     * Whether the call passes an argument by reference
     *
     * @param array<int, FunctionLikeParameter> $function_params
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    public static function passesByReference(array $function_params, array $args): bool
    {
        foreach ($args as $offset => $arg) {
            $param_offset = self::getParamOffsetOfArg($function_params, $arg, $offset);

            if ($param_offset === null) {
                continue;
            }

            if ($function_params[$param_offset]->by_ref
                || ($arg->unpack && array_any(
                    array_slice($function_params, $param_offset),
                    static fn(FunctionLikeParameter $param): bool => $param->by_ref,
                ))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The offset of the parameter an argument is passed to: the one it is named after, else the one at its position, a
     * variadic one taking the rest, named arguments included. An unpacked argument starts at that parameter, and may
     * go on to those after it.
     *
     * @param array<int, FunctionLikeParameter> $function_params
     * @psalm-capabilities read-props
     */
    public static function getParamOffsetOfArg(
        array $function_params,
        PhpParser\Node\Arg $arg,
        int $argument_offset,
    ): ?int {
        if ($arg->name) {
            foreach ($function_params as $param_offset => $function_param) {
                if ($function_param->name === $arg->name->name) {
                    return $param_offset;
                }
            }
        } elseif (isset($function_params[$argument_offset])) {
            return $argument_offset;
        }

        $last_offset = count($function_params) - 1;

        return $last_offset >= 0 && $function_params[$last_offset]->is_variadic ? $last_offset : null;
    }

    /**
     * Whether the argument is given to a builtin function that takes a callable there as any other value, without
     * calling it: `is_callable([$this, 'method'])`, `count([$this, 'method'])`
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function isBuiltinOnlyReadingCallable(?string $method_id, ?FunctionLikeParameter $param): bool
    {
        if ($method_id === null
            || $param?->type === null
            || str_contains($method_id, '::')
            || !InternalCallMapHandler::inCallMap($method_id)
        ) {
            return false;
        }

        // what `call_user_func()` gives the callable it calls is `mixed` too
        return strtolower($method_id) === 'is_callable'
            || (!$param->type->hasMixed() && !$param->type->hasCallableType());
    }

    /**
     * $param with the conditionals in the params of its callables replaced by the branches the call's final bounds
     * decide (see getFinalBounds()). The closure typing and the check of an argument both take the param from here,
     * so they agree on what a closure given for it takes.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @param bool $with_mixed whether a conditional whose branches hold `mixed` is decided too
     */
    private static function withConditionalsInCallableParamsDecided(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
        array $function_params,
        int $argument_offset,
        FunctionLikeParameter $param,
        ?TemplateResult $template_result,
        bool $with_mixed = true,
    ): FunctionLikeParameter {
        if (!$param->type || !TemplateInferredTypeReplacer::hasConditionalInCallableParams($param->type)) {
            return $param;
        }

        return $param->setType(TemplateInferredTypeReplacer::decideConditionalsInCallableParams(
            $param->type,
            self::getFinalBounds(
                $statements_analyzer,
                $context,
                $args,
                $function_params,
                $argument_offset,
                $template_result,
            ),
            $statements_analyzer->codebase,
            $with_mixed,
        ));
    }

    /**
     * The bounds of the call's templates that no argument from $argument_offset on changes: those the receiver gives
     * or the constructed class fixes, which no argument changes, and those the arguments written before it give. A
     * template is left out when it is named by the param of an argument from $argument_offset on, of an unpacked
     * argument, of a closure (closures are not always analysed in the written order), or of an omitted param with a
     * default value. A conditional type binds nothing, but the branch it takes may: the templates of the branches of
     * the params of the other arguments count too. The bounds are read from the arguments, not from those the call
     * has so far: closure typing sees the arguments analysed before the closure, the argument check sees them all.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     */
    private static function getFinalBounds(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
        array $function_params,
        int $argument_offset,
        ?TemplateResult $template_result,
    ): TemplateResult {
        $template_types = [];
        // without and with the templates of the branches of conditionals
        $param_templates = [];
        $other_param_templates = [];

        foreach ($function_params as $function_param) {
            $param_templates[$function_param->name] = [];
            $other_param_templates[$function_param->name] = [];

            if (!$function_param->type) {
                continue;
            }

            $collector = new TemplateTypeCollector(true, with_conditionals: false);
            $collector->traverse($function_param->type);

            foreach ($collector->getTemplateTypes() as $template) {
                $param_templates[$function_param->name][$template->param_name . ':' . $template->defining_class] = true;
            }

            $collector = new TemplateTypeCollector(true, with_conditionals: false, with_conditional_branches: true);
            $collector->traverse($function_param->type);

            foreach ($collector->getTemplateTypes() as $template) {
                $other_param_templates[$function_param->name][$template->param_name . ':' . $template->defining_class]
                    = true;
                $template_types[$template->param_name][$template->defining_class] = $template->as;
            }
        }

        $bound_later = [];
        $given = [];
        $earlier_args = [];

        foreach ($args as $offset => $arg) {
            if ($arg->unpack) {
                // it may be given for any param from its position on
                foreach ($function_params as $param_offset => $function_param) {
                    if ($param_offset >= $offset) {
                        $bound_later += $other_param_templates[$function_param->name];
                        $given[$function_param->name] = true;
                    }
                }

                continue;
            }

            $param = self::getParamOfArg($function_params, $arg, $offset);

            if (!$param) {
                continue;
            }

            $given[$param->name] = true;

            if ($offset === $argument_offset) {
                $bound_later += $param_templates[$param->name];
            } elseif ($offset > $argument_offset
                || $arg->value instanceof PhpParser\Node\Expr\Closure
                || $arg->value instanceof PhpParser\Node\Expr\ArrowFunction
                || ($arg->value instanceof PhpParser\Node\Expr\Array_ && self::holdsClosure($arg->value))
            ) {
                $bound_later += $other_param_templates[$param->name];
            } else {
                $bound_later += array_diff_key($other_param_templates[$param->name], $param_templates[$param->name]);
                $earlier_args[$offset] = [$arg->value, $param];
            }
        }

        foreach ($function_params as $function_param) {
            if ($function_param->is_optional && !isset($given[$function_param->name])) {
                $bound_later += $other_param_templates[$function_param->name];
            }
        }

        $codebase = $statements_analyzer->codebase;
        $arg_bounds = new TemplateResult($template_types, []);

        ksort($earlier_args);

        foreach ($earlier_args as $offset => [$arg_value, $param]) {
            $arg_value_type = $statements_analyzer->node_data->getType($arg_value);

            if ($param->type && $arg_value_type) {
                TemplateStandinTypeReplacer::fillTemplateResult(
                    $param->type,
                    $arg_bounds,
                    $codebase,
                    $statements_analyzer,
                    $arg_value_type,
                    $offset,
                    $context->self,
                    $context->calling_method_id ?? $context->calling_function_id,
                    by_ref: $param->by_ref,
                );
            }
        }

        $final_bounds = new TemplateResult($template_types, []);
        $final_bounds->static_class_type = $template_result?->static_class_type;
        $final_bounds->static_class_is_final = $template_result !== null && $template_result->static_class_is_final;

        // what the receiver binds or the constructed class fixes, which no argument changes (null when unknown: a `*`)
        $owned = $template_result->receiver_bindings ?? [];

        if ($template_result?->constructed_class !== null) {
            foreach (array_keys(array_merge(...array_values($template_types))) as $defining_class) {
                foreach (self::getTemplatesTheConstructedClassFixes(
                    $codebase,
                    $template_result->constructed_class,
                    $defining_class,
                ) as $template_name => $fixed_type) {
                    $owned[$template_name][$defining_class] = $fixed_type;
                }
            }
        }

        foreach ($template_result->star_bindings ?? [] as $template_name => $star_bindings_by_class) {
            foreach ($star_bindings_by_class as $defining_class => $_) {
                $owned[$template_name][$defining_class] = null;
            }
        }

        foreach ($owned as $template_name => $types_by_class) {
            foreach ($types_by_class as $defining_class => $type) {
                if ($type !== null && !isset($bound_later[$template_name . ':' . $defining_class])) {
                    $final_bounds->lower_bounds[$template_name][$defining_class] = [new TemplateBound($type)];
                }
            }
        }

        foreach ($arg_bounds->lower_bounds as $template_name => $bounds_by_class) {
            foreach ($bounds_by_class as $defining_class => $bounds) {
                if (!isset($bound_later[$template_name . ':' . $defining_class])
                    && !array_key_exists($defining_class, $owned[$template_name] ?? [])
                ) {
                    $final_bounds->lower_bounds[$template_name][$defining_class] = $bounds;
                }
            }
        }

        return $final_bounds;
    }

    /**
     * A closure whose parameters are typed by templates that only later arguments bind is analysed after those
     * arguments (`map(fn($x) => ..., $list)`), unless analysing the arguments in between first can change what the
     * closure sees.
     *
     * One given to a constructor is typed for all the values the object will give it: it keeps its place if later
     * code may widen the template, if it declares a type, which would be narrowed, or if what it returns widens the
     * template.
     *
     * @param list<PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @return array<int, PhpParser\Node\Arg>
     */
    private static function withClosuresAfterTheArgumentsBindingTheirParams(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
        array $function_params,
        TemplateResult $template_result,
    ): array {
        if (count($args) < 2
            || !array_any(
                $args,
                static fn(PhpParser\Node\Arg $arg): bool => $arg->value instanceof PhpParser\Node\Expr\Closure
                    || $arg->value instanceof PhpParser\Node\Expr\ArrowFunction
                    || $arg->value instanceof PhpParser\Node\Expr\Array_ && self::holdsClosure($arg->value),
            )
        ) {
            return $args;
        }

        // a static call names the class too, but gives the templates it binds
        $settled_templates = $template_result->constructed_class !== null && $template_result->template_types === []
            ? self::getTemplatesSettledByConstructor(
                $statements_analyzer->codebase,
                $template_result->constructed_class,
            )
            : null;

        if ($settled_templates === []) {
            return $args;
        }

        $bound_templates = [];
        $by_ref_offsets = [];
        $needed_templates = [];

        foreach ($args as $offset => $arg) {
            $param = self::getParamOfArg($function_params, $arg, $offset);
            $bound_templates[$offset] = self::getTemplatesOfPassedParams($args, $function_params, $offset);

            if ($param?->by_ref) {
                $by_ref_offsets[$offset] = true;
            }

            if (!$param || !$param->type || $arg->unpack || !self::mayBeAnalyzedAfterOtherArguments($arg->value)) {
                continue;
            }

            foreach (self::getClosuresWithExpectedType(
                $statements_analyzer,
                $context,
                $arg->value,
                $param->type,
                $template_result->static_class_type,
            ) as [$closure, $closure_type]) {
                if ($settled_templates !== null && array_any(
                    $closure->getParams(),
                    static fn(PhpParser\Node\Param $closure_param): bool => $closure_param->type !== null,
                )) {
                    unset($needed_templates[$offset]);
                    continue 2;
                }

                foreach ($closure_type->getAtomicTypes() as $atomic) {
                    if ($atomic instanceof TCallable || $atomic instanceof TClosure) {
                        $returned_templates = $atomic->return_type
                            ? self::getTemplateKeys($atomic->return_type)
                            : [];

                        foreach ($atomic->params ?? [] as $callable_param) {
                            if (!$callable_param->type) {
                                continue;
                            }

                            $callable_param_templates = self::getTemplateKeys($callable_param->type);

                            if ($settled_templates !== null
                                && (array_diff_key($callable_param_templates, $settled_templates)
                                    || array_intersect_key($callable_param_templates, $returned_templates))
                            ) {
                                unset($needed_templates[$offset]);
                                continue 4;
                            }

                            // a parameter typed by what the closure returns (the carry of
                            // `reduce(fn($carry, $x) => ..., $init)`) is widened by the closure, so the later argument
                            // must not fix it first
                            if (!array_intersect_key($callable_param_templates, $returned_templates)) {
                                $needed_templates[$offset] = ($needed_templates[$offset] ?? [])
                                    + $callable_param_templates;
                            }
                        }
                    }
                }
            }
        }

        $known = [];
        foreach ($template_result->lower_bounds as $template_name => $bounds) {
            foreach ($bounds as $defining_entity => $_) {
                $known[$template_name . ':' . $defining_entity] = true;
            }
        }

        // the templates each closure waits for: those only a later argument binds
        $waits_for = [];
        $bound_before = $known;
        $bound_by_ref_before = [];
        foreach ($args as $offset => $_) {
            if (isset($needed_templates[$offset])) {
                $bound_later = [];
                foreach ($bound_templates as $later_offset => $later_templates) {
                    if ($later_offset > $offset) {
                        $bound_later += isset($by_ref_offsets[$later_offset])
                            ? array_diff_key($later_templates, $bound_by_ref_before)
                            : $later_templates;
                    }
                }

                $missing = array_diff_key(array_intersect_key($needed_templates[$offset], $bound_later), $bound_before);

                if ($missing !== []) {
                    $waits_for[$offset] = $missing;
                }
            }

            // a closure after an argument passed by reference still waits for the values the function may write to it
            if (isset($by_ref_offsets[$offset])) {
                $bound_by_ref_before += $bound_templates[$offset];
            } else {
                $bound_before += $bound_templates[$offset];
            }
        }

        if ($waits_for === []) {
            return $args;
        }

        // the templates the values given after each argument bind
        $bound_after = [];
        $bound_by_later_values = [];
        foreach (array_reverse($args, true) as $offset => $arg) {
            $bound_after[$offset] = $bound_by_later_values;

            if (!$arg->value instanceof PhpParser\Node\Expr\Closure
                && !$arg->value instanceof PhpParser\Node\Expr\ArrowFunction
                && !($arg->value instanceof PhpParser\Node\Expr\Array_ && self::holdsClosure($arg->value))
            ) {
                $bound_by_later_values += $bound_templates[$offset];
            }
        }

        /** @var array<int, PhpParser\Node\Arg> $ordered */
        $ordered = [];
        /** @var array<int, true> $waiting */
        $waiting = [];
        /**
         * @param array<string, true> $still_bound the templates that arguments not analysed yet may widen
         * @psalm-capabilities read-props|write-this-props|write-refs
         */
        $flush = static function (array $still_bound) use (
            &$ordered,
            &$waiting,
            &$known,
            $waits_for,
            $bound_templates,
            $args,
        ): void {
            do {
                $emitted = false;
                foreach ($waiting as $waiting_offset => $_) {
                    if (!array_diff_key($waits_for[$waiting_offset], $known)
                        && !array_intersect_key($waits_for[$waiting_offset], $still_bound)
                    ) {
                        $ordered[$waiting_offset] = $args[$waiting_offset];
                        $known += $bound_templates[$waiting_offset];
                        unset($waiting[$waiting_offset]);
                        $emitted = true;
                    }
                }
            } while ($emitted);
        };

        foreach ($args as $offset => $arg) {
            if (isset($waits_for[$offset]) && array_diff_key($waits_for[$offset], $known)) {
                $waiting[$offset] = true;
                continue;
            }

            // the closure would see what an argument analysed before it assigns
            if ($waiting && self::mayChangeTheScope($arg, $function_params, $offset)) {
                $flush([]);

                if ($waiting) {
                    return $args;
                }
            }

            $ordered[$offset] = $arg;
            $known += isset($by_ref_offsets[$offset])
                ? array_diff_key($bound_templates[$offset], $bound_after[$offset])
                : $bound_templates[$offset];
            $flush($bound_after[$offset]);
        }

        foreach ($waiting as $waiting_offset => $_) {
            $ordered[$waiting_offset] = $args[$waiting_offset];
        }

        return $ordered;
    }

    /**
     * The templates in the types of the parameters the argument may pass
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getTemplatesOfPassedParams(array $args, array $function_params, int $offset): array
    {
        $unpack = $args[$offset]->unpack;

        if ($unpack) {
            // the unpacked arguments before may be empty
            $offset = array_find_key($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack) ?? $offset;
        }

        $param_offset = self::getParamOffsetOfArg($function_params, $args[$offset], $offset);
        $templates = [];

        // an unpacked argument may go on to the parameters after the first one
        foreach ($param_offset === null
            ? []
            : array_slice($function_params, $param_offset, $unpack ? null : 1) as $param
        ) {
            $templates += $param->type ? self::getTemplateKeys($param->type) : [];
        }

        return $templates;
    }

    /**
     * Whether the argument is a closure, or an array literal of closures and constants, that can be analysed after the
     * arguments written after it. Building a closure that captures by reference defines the variable (`use (&$n)`),
     * which a later argument may read, and a later argument may change what another item reads: they keep their place.
     *
     * @psalm-capabilities read-props
     */
    private static function mayBeAnalyzedAfterOtherArguments(PhpParser\Node\Expr $expr): bool
    {
        if ($expr instanceof PhpParser\Node\Expr\Closure) {
            return !$expr->getDocComment()
                && !array_any($expr->uses, static fn(PhpParser\Node\ClosureUse $use): bool => $use->byRef);
        }

        if ($expr instanceof PhpParser\Node\Expr\ArrowFunction) {
            return !$expr->getDocComment();
        }

        return $expr instanceof PhpParser\Node\Expr\Array_
            && array_all(
                $expr->items,
                static fn(PhpParser\Node\ArrayItem $item): bool => !$item->unpack
                    && ($item->key === null || self::isConstant($item->key))
                    && (self::isConstant($item->value) || self::mayBeAnalyzedAfterOtherArguments($item->value)),
            );
    }

    /**
     * @psalm-mutation-free
     */
    private static function isConstant(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Scalar\String_
            || $expr instanceof PhpParser\Node\Scalar\Int_
            || $expr instanceof PhpParser\Node\Scalar\Float_
            || $expr instanceof PhpParser\Node\Expr\ConstFetch
            || $expr instanceof PhpParser\Node\Expr\ClassConstFetch
                && $expr->class instanceof PhpParser\Node\Name
                && $expr->name instanceof PhpParser\Node\Identifier;
    }

    /**
     * @psalm-mutation-free
     */
    private static function holdsClosure(PhpParser\Node\Expr\Array_ $array): bool
    {
        return array_any(
            $array->items,
            static fn(PhpParser\Node\ArrayItem $item): bool => $item->value instanceof PhpParser\Node\Expr\Closure
                || $item->value instanceof PhpParser\Node\Expr\ArrowFunction
                || $item->value instanceof PhpParser\Node\Expr\Array_ && self::holdsClosure($item->value),
        );
    }

    /**
     * The closure an expression is, or those an array literal holds at any depth, with the type expected of each
     *
     * @param string|TNamedObject|null $static_class_type what `static` is in the expected type, null when not known
     * @return array<int, array{PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction, Union, bool}> by
     *     object id; the boolean is whether a docblock is written before the closure in the array
     */
    private static function getClosuresWithExpectedType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $expr,
        Union $expected_type,
        string|TNamedObject|null $static_class_type,
    ): array {
        if ($expr instanceof PhpParser\Node\Expr\Closure || $expr instanceof PhpParser\Node\Expr\ArrowFunction) {
            return [spl_object_id($expr) => [$expr, $expected_type, false]];
        }

        if (!$expr instanceof PhpParser\Node\Expr\Array_ || !self::holdsClosure($expr)) {
            return [];
        }

        $codebase = $statements_analyzer->codebase;
        $key_types = self::getItemKeyTypes($statements_analyzer, $context, $expr);
        $array_types = self::getArrayTypesAccepting(
            $statements_analyzer,
            $context,
            $expr,
            $key_types,
            self::getArrayTypes($expected_type),
            $static_class_type,
        );
        $closures = [];

        foreach ($key_types as $i => $key_type) {
            $item = $expr->items[$i];
            $item_type = self::getExpectedItemType($codebase, $array_types, $key_type);

            if ($item_type === null) {
                continue;
            }

            foreach (self::getClosuresWithExpectedType(
                $statements_analyzer,
                $context,
                $item->value,
                $item_type,
                $static_class_type,
            ) as $id => [$closure, $closure_type, $has_docblock]) {
                $closures[$id] = [
                    $closure,
                    $closure_type,
                    $has_docblock || $closure === $item->value && $item->getDocComment() !== null,
                ];
            }
        }

        return $closures;
    }

    /**
     * The type of the key of each item of an array literal that is not analysed yet, except the unpacked items
     *
     * @return array<int, Union>
     */
    private static function getItemKeyTypes(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\Array_ $array,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $offsets = new ArrayCreationInfo();
        $key_types = [];

        foreach ($array->items as $i => $item) {
            if ($item->unpack) {
                $offsets->int_offset_known = false;
            } elseif ($item->key !== null) {
                $key_type = self::inferTypeBeforeAnalysis($statements_analyzer, $context, $item->key);
                $key_type = $key_type === null || $key_type->hasMixed()
                    ? Type::getArrayKey()
                    : ArrayAnalyzer::castArrayKeyType($key_type);

                if ($key_type->isSingleIntLiteral()) {
                    $offsets->addExplicitIntKey(
                        $key_type->getSingleIntLiteral()->value,
                        $codebase->analysis_php_version_id >= 8_00_00,
                    );
                } elseif (UnionTypeComparator::canExpressionTypesBeIdentical($codebase, Type::getInt(), $key_type)) {
                    $offsets->int_offset_known = false;
                }

                $key_types[$i] = $key_type;
            } elseif (!$offsets->int_offset_known) {
                $key_types[$i] = Type::getInt();
            } elseif ($offsets->int_offset !== PHP_INT_MAX) {
                $offsets->int_key_seen = true;
                $key_types[$i] = Type::getInt(false, ++$offsets->int_offset);
            }
        }

        return $key_types;
    }

    /**
     * The type of a constant expression or a variable of an argument that is not analysed yet
     */
    private static function inferTypeBeforeAnalysis(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $expr,
    ): ?Union {
        if ($expr instanceof PhpParser\Node\Expr\Variable) {
            return is_string($expr->name) ? $context->vars_in_scope['$' . $expr->name] ?? null : null;
        }

        $type = SimpleTypeInferer::infer(
            $statements_analyzer->codebase,
            new NodeDataProvider(),
            $expr,
            $statements_analyzer->getAliases(),
            $statements_analyzer,
            null,
            $context->self,
        );

        if ($type === null && $expr instanceof PhpParser\Node\Expr\ConstFetch) {
            return ConstFetchAnalyzer::getFetchedConstType($statements_analyzer, $expr, $context);
        }

        return $type;
    }

    /**
     * The array types of a union, with the shapes it has kept apart
     *
     * @return list<TKeyedArray|TArray|TIterable>
     * @psalm-pure
     */
    private static function getArrayTypes(Union $type): array
    {
        $array_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                $array_types = [...$array_types, ...$atomic_type->getDisjointMembers()];
            } elseif ($atomic_type instanceof TArray || $atomic_type instanceof TIterable) {
                $array_types[] = $atomic_type;
            } elseif ($atomic_type instanceof TTemplateParam) {
                $array_types = [...$array_types, ...self::getArrayTypes($atomic_type->as)];
            }
        }

        return $array_types;
    }

    /**
     * Without the shapes the array can't be one of, given the values known before it is analysed:
     * `['type' => 'b', 'cb' => fn($x) => ...]` is not an `array{type: 'a', cb: callable(int): void}`
     *
     * @param array<int, Union> $key_types
     * @param list<TKeyedArray|TArray|TIterable> $array_types
     * @return list<TKeyedArray|TArray|TIterable>
     */
    private static function getArrayTypesAccepting(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\Array_ $array,
        array $key_types,
        array $array_types,
        string|TNamedObject|null $static_class_type,
    ): array {
        if (count($array_types) < 2) {
            return $array_types;
        }

        $codebase = $statements_analyzer->codebase;
        $accepting = $array_types;
        $seen_keys = [];

        // a later item, unpacked or at an unknown key, may replace a value, and the last one of a key is the array's
        foreach (array_reverse($array->items, true) as $i => $item) {
            $key = isset($key_types[$i]) ? self::getLiteralKey($key_types[$i]) : null;

            if ($key === null) {
                break;
            }

            if (isset($seen_keys[$key])) {
                continue;
            }

            $seen_keys[$key] = true;

            $value_type = $item->value instanceof PhpParser\Node\Expr\Array_
                ? null
                : self::inferTypeBeforeAnalysis($statements_analyzer, $context, $item->value);

            if ($value_type === null || $value_type->hasMixed()) {
                continue;
            }

            $accepting = array_values(array_filter(
                $accepting,
                static function (TKeyedArray|TArray|TIterable $array_type) use (
                    $codebase,
                    $static_class_type,
                    $key,
                    $value_type,
                ): bool {
                    if (!$array_type instanceof TKeyedArray || !isset($array_type->properties[$key])) {
                        return true;
                    }

                    // `value-of<...>` is compared as the values it stands for
                    $property = TypeExpander::expandUnion(
                        $codebase,
                        $array_type->properties[$key],
                        null,
                        $static_class_type,
                        null,
                    );

                    // `static::A` of a class that isn't known
                    if (array_any(
                        $property->getAtomicTypes(),
                        static fn(Atomic $type): bool => $type instanceof TClassConstant,
                    )) {
                        return true;
                    }

                    return UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $value_type, $property)
                        // an int is accepted for a float
                        || UnionTypeComparator::isContainedBy($codebase, $value_type, $property);
                },
            ));
        }

        return $accepting;
    }

    /**
     * @psalm-pure
     */
    private static function getLiteralKey(Union $key_type): int|string|null
    {
        if ($key_type->isSingleIntLiteral()) {
            return $key_type->getSingleIntLiteral()->value;
        }

        return $key_type->isSingleStringLiteral() ? $key_type->getSingleStringLiteral()->value : null;
    }

    /**
     * The type the arrays have at a key, null when they have none there or when it may be anything
     *
     * @param list<TKeyedArray|TArray|TIterable> $array_types
     */
    private static function getExpectedItemType(Codebase $codebase, array $array_types, Union $key_type): ?Union
    {
        $key = self::getLiteralKey($key_type);
        $item_type = null;

        foreach ($array_types as $array_type) {
            $properties = [];
            $generic_params = $array_type instanceof TKeyedArray
                ? $array_type->fallback_params
                : $array_type->type_params;

            if ($array_type instanceof TKeyedArray) {
                if ($key !== null && isset($array_type->properties[$key])) {
                    $properties = [$array_type->properties[$key]];
                    $generic_params = null;
                } elseif ($key === null) {
                    foreach ($array_type->properties as $property_key => $property) {
                        $property_key_type = is_int($property_key)
                            ? Type::getInt(false, $property_key)
                            : Type::getString($property_key);

                        if (UnionTypeComparator::canExpressionTypesBeIdentical(
                            $codebase,
                            $key_type,
                            $property_key_type,
                        )) {
                            $properties[] = $property;
                        }
                    }
                }
            }

            if ($generic_params !== null
                && UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $key_type, $generic_params[0])
            ) {
                $properties[] = $generic_params[1];
            }

            foreach ($properties as $property) {
                if ($property->hasMixed()) {
                    return null;
                }

                $item_type = Type::combineUnionTypes($item_type, $property, $codebase);
            }
        }

        return $item_type;
    }

    /**
     * @return array<string, true>
     * @psalm-pure
     */
    private static function getTemplateKeys(Union $type): array
    {
        $keys = [];

        foreach ($type->getTemplateTypes() as $template_type) {
            $keys[$template_type->param_name . ':' . $template_type->defining_class] = true;
        }

        return $keys;
    }

    /**
     * Whether analysing the argument may change what a closure written before it sees: an assignment, a by-reference
     * argument, or a closure of its own, which keeps the written order too (`map(fn($x) => ...,
     * array_map(fn($y) => ..., $l))` types `$x` as before)
     *
     * @param array<int, FunctionLikeParameter> $function_params
     */
    private static function mayChangeTheScope(
        PhpParser\Node\Arg $arg,
        array $function_params,
        int $offset,
    ): bool {
        if ($arg->byRef || self::getParamOfArg($function_params, $arg, $offset)?->by_ref) {
            return true;
        }

        return (new PhpParser\NodeFinder())->findFirst(
            $arg->value,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\Assign
                || $node instanceof PhpParser\Node\Expr\AssignOp
                || $node instanceof PhpParser\Node\Expr\AssignRef
                || $node instanceof PhpParser\Node\Expr\PreInc
                || $node instanceof PhpParser\Node\Expr\PreDec
                || $node instanceof PhpParser\Node\Expr\PostInc
                || $node instanceof PhpParser\Node\Expr\PostDec
                || $node instanceof PhpParser\Node\Expr\Closure
                || $node instanceof PhpParser\Node\Expr\ArrowFunction,
        ) !== null;
    }

    /**
     * A closure given to a constructor takes its params from the class templates the arguments analysed before it
     * bound, as from the templates of a function: they are bound from the arguments only once the whole call is checked
     *
     * @param array<int, PhpParser\Node\Arg> $args in the order of their analysis
     * @param array<int, FunctionLikeParameter> $function_params
     */
    private static function withClassTemplatesOfAConstructor(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $function_params,
        int $argument_offset,
        Context $context,
        TemplateResult $template_result,
    ): TemplateResult {
        if ($template_result->constructed_class === null || $template_result->template_types !== []) {
            return $template_result;
        }

        $codebase = $statements_analyzer->codebase;
        $constructed_class = $template_result->constructed_class;
        // the params are those of the class declaring the constructor, with the templates of that class
        $constructed_storage = $codebase->classlike_storage_provider->get($constructed_class);
        $declaring_class = $constructed_storage->declaring_method_ids['__construct']->fq_class_name
            ?? $constructed_class;
        $storage = $codebase->classlike_storage_provider->get($declaring_class);

        if ($storage->template_types === null || $storage->template_types === []) {
            return $template_result;
        }

        $result = clone $template_result;
        $result->template_types = $storage->template_types;

        foreach ($args as $offset => $_) {
            if ($offset === $argument_offset) {
                break;
            }

            self::bindTemplatesOfArgument($statements_analyzer, $context, $args, $function_params, $offset, $result);
        }

        $fixed_types = self::getTemplatesTheConstructedClassFixes($codebase, $constructed_class, $declaring_class);

        foreach ($fixed_types as $template_name => $fixed_type) {
            if ($fixed_type !== null) {
                $result->lower_bounds[$template_name][$declaring_class] = [new TemplateBound($fixed_type)];
            } else {
                unset($result->lower_bounds[$template_name][$declaring_class]);
            }
        }

        return $result;
    }

    /**
     * The templates in the params of the constructor of the class that only its arguments bind: nothing done with the
     * object later widens them
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    private static function getTemplatesSettledByConstructor(Codebase $codebase, string $constructed_class): array
    {
        $constructed_storage = $codebase->classlike_storage_provider->get($constructed_class);
        $declaring_class = $constructed_storage->declaring_method_ids['__construct']->fq_class_name
            ?? $constructed_class;
        $template_types = $codebase->classlike_storage_provider->get($declaring_class)->template_types ?? [];

        if ($template_types === []) {
            return [];
        }

        $unconstrainable = NewAnalyzer::getUnconstrainableTemplates($codebase, $constructed_storage);
        $settled = [];

        foreach ($template_types as $template_name => $_) {
            $own_templates = $declaring_class === $constructed_class ? [$template_name => true] : [];
            $extended_type = $constructed_storage->template_extended_params[$declaring_class][$template_name] ?? null;

            foreach ($extended_type?->getTemplateTypes() ?? [] as $template_type) {
                $own_templates[$template_type->param_name] = true;
            }

            if (!array_diff_key($own_templates, $unconstrainable)) {
                $settled[$template_name . ':' . $declaring_class] = true;
            }
        }

        return $settled;
    }

    /**
     * The templates of $declaring_class that the constructed class fixes (`@extends Events<int>`), by name: the type,
     * whatever the arguments are, or null for one holding templates of the constructed class, which only the whole
     * call binds
     *
     * @return array<string, ?Union>
     * @psalm-capabilities read-props
     */
    private static function getTemplatesTheConstructedClassFixes(
        Codebase $codebase,
        string $constructed_class,
        string $declaring_class,
    ): array {
        if ($declaring_class === $constructed_class) {
            return [];
        }

        $fixed = [];
        $constructed_storage = $codebase->classlike_storage_provider->get($constructed_class);

        foreach ($constructed_storage->template_extended_params[$declaring_class] ?? [] as $template_name => $type) {
            if ($type->hasTemplate()) {
                continue;
            }

            $collector = new TemplateTypeCollector(true);
            $collector->traverseArray($type->getAtomicTypes());

            $fixed[$template_name] = $collector->getTemplateTypes() === [] ? $type : null;
        }

        return $fixed;
    }

    /**
     * A closure whose parameters declare no type, given for a generic callable, is generic itself: its parameters
     * take the types of the callable's, with the callable's templates as its own, which hold rigid in its body, as
     * those a closure declares with `@template` do. Its type then has the templates. A closure with a default value
     * or a variadic parameter is typed by none, as what an omitted argument gives is not the callable's.
     *
     * A closure given here declares no templates (it has no docblock): those its storage has are those an analysis
     * of the call gave it before, which another analysis gives again, e.g. for another receiver or class using a trait.
     */
    private static function typeClosureByGenericCallable(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $closure_storage,
        string $owner,
        Union $hint_type,
        TemplateResult $template_result,
    ): void {
        $callable_types = $hint_type->getCallableTypes() ?: $hint_type->getClosureTypes();
        $callable = count($callable_types) === 1 ? reset($callable_types) : null;

        if ($closure_storage->template_types !== null) {
            ClosureAnalyzer::resetInferredParamTypes($closure_storage);
        }

        if ($callable === null || $callable->templates === null) {
            return;
        }

        foreach ($closure_storage->params as $param_storage) {
            if ($param_storage->signature_type !== null
                || $param_storage->default_type !== null
                || $param_storage->is_variadic
            ) {
                return;
            }
        }

        $codebase = $statements_analyzer->codebase;
        $callable = CallableTemplates::withInferredBounds($codebase, $callable, $template_result);
        $names = CallableTemplates::getScopeNames($codebase, $statements_analyzer);

        $aliases = $statements_analyzer->getAliases();

        // nor may a template of a function-like have the name of a class
        foreach ($callable->templates ?? [] as $template) {
            if (CallableTemplates::isClassName($codebase, $template->name, $aliases)) {
                $names[$template->name] = true;
            }
        }

        // the body sees the templates of the scope, which the closure's must not hide
        [$opened, $template_params, $defaults] = CallableTemplates::open(
            $codebase,
            CallableTemplates::renameAway($codebase, $callable, $names, $aliases),
            $owner,
        );

        $param_types = [];

        foreach (array_keys($closure_storage->params) as $offset) {
            $type = CallableTemplates::getParamAt($opened->params ?? [], $offset)?->type;

            if ($type !== null) {
                $param_types[$offset] = $type;
            }
        }

        // a closure without parameters to type is compared as written
        if ($param_types === []) {
            return;
        }

        foreach ($param_types as $offset => $type) {
            $closure_storage->params[$offset]->type = $type;
            $closure_storage->params[$offset]->type_inferred = true;
        }

        $template_types = [];

        foreach ($template_params as $offset => $template_param) {
            $template_types[$template_param->param_name] = [$owner => $template_param->as];

            if ($defaults[$offset] !== null) {
                $closure_storage->template_defaults[$template_param->param_name] = $defaults[$offset];
            }
        }

        $closure_storage->template_types = $template_types;
        $closure_storage->template_types_inferred = true;
    }

    /**
     * The callable whose parameters type those of a closure argument: for some functions of arrays, it takes what the
     * arrays given to the call hold
     *
     * @param array<int, PhpParser\Node\Arg> $args
     */
    private static function getCallableTypeOfClosureArg(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        ?string $method_id,
        TemplateResult $template_result,
        int $argument_offset,
        PhpParser\Node\Arg $arg,
        Union $param_type,
    ): Union {
        if (($argument_offset === 1 && in_array($method_id, self::ARRAY_FILTERLIKE, true) && count($args) === 2)
            || ($argument_offset === 0 && $method_id === 'array_map' && count($args) >= 2)
        ) {
            $function_like_params = [];

            if ($method_id === 'array_map') {
                // by position: an argument that is not an array gives its parameter no type
                for ($offset = 1, $arg_count = count($args); $offset < $arg_count; $offset++) {
                    $function_like_params[] = isset($template_result->lower_bounds['ArrayValue' . $offset])
                        ? self::getTemplatedCallableParam('ArrayValue' . $offset, $method_id)
                        : new FunctionLikeParameter('function', false);
                }
            } else {
                // the callback receives the value, then the key (except for array_filter without a mode)
                foreach (['ArrayValue0', 'ArrayKey0'] as $template_name) {
                    if (!isset($template_result->lower_bounds[$template_name])) {
                        break;
                    }

                    $function_like_params[] = self::getTemplatedCallableParam($template_name, $method_id);
                }
            }

            return new Union([
                new TCallable(
                    $function_like_params,
                ),
            ]);
        }

        if ($argument_offset === 1
            && ($method_id === 'array_walk' || $method_id === 'array_walk_recursive')
            && isset($args[0])
            && !$args[0]->unpack
            && $args[0]->name === null
            && ($array_type = $statements_analyzer->node_data->getType($args[0]->value))
            && ($element_types = ArrayFunctionArgumentsAnalyzer::getArrayWalkElementTypes(
                $array_type,
                $statements_analyzer->codebase,
                $method_id === 'array_walk_recursive',
            ))
        ) {
            // the callback receives the value, then the key; a value it takes by reference may be given any type
            $callback_params = $arg->value instanceof PhpParser\Node\FunctionLike ? $arg->value->getParams() : [];
            $by_ref_value = isset($callback_params[0]) && $callback_params[0]->byRef;
            $value_type = $by_ref_value ? Type::getMixed() : $element_types[1];

            $element_params = [
                new FunctionLikeParameter('value', $by_ref_value, $value_type, $value_type),
                new FunctionLikeParameter('key', false, $element_types[0], $element_types[0]),
            ];

            // a variadic parameter also takes the extra argument: give no type from it on
            foreach ($callback_params as $offset => $callback_param) {
                if ($callback_param->variadic) {
                    $element_params = array_slice($element_params, 0, $offset);
                    break;
                }
            }

            return $element_params !== [] ? new Union([new TCallable($element_params)]) : $param_type;
        }

        $function_id = strtolower((string) $method_id);

        if (in_array($function_id, self::ARRAY_USER_COMPARE, true)) {
            $compare_callable = ArrayFunctionArgumentsAnalyzer::getUserCompareCallable(
                $statements_analyzer,
                $function_id,
                $args,
                $argument_offset,
            );

            if ($compare_callable === null) {
                return $param_type;
            }

            // a variadic first parameter takes both compared items
            if ($arg->value instanceof PhpParser\Node\FunctionLike
                && ($arg->value->getParams()[0] ?? null)?->variadic
                && isset($compare_callable->params[0], $compare_callable->params[1])
            ) {
                $compared_param = $compare_callable->params[0]->setType(Type::combineUnionTypes(
                    $compare_callable->params[0]->type,
                    $compare_callable->params[1]->type,
                    $statements_analyzer->codebase,
                ));

                return new Union([new TCallable([$compared_param, $compared_param])]);
            }

            return new Union([$compare_callable]);
        }

        return $param_type;
    }

    /**
     * @param   array<int, PhpParser\Node\Arg>  $args
     * @param   array<int, FunctionLikeParameter> $function_params
     * @param   array<string, array<string, Union>> $carry_types what the templates the closure takes and returns
     *          are, if not what the other arguments bound them to
     */
    private static function handleClosureArg(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $function_params,
        ?string $method_id,
        Context $context,
        TemplateResult $template_result,
        int $argument_offset,
        PhpParser\Node\Arg $arg,
        FunctionLikeParameter $param,
        array $carry_types = [],
    ): void {
        $template_result = TemplateLowerBoundInference::preview(
            $statements_analyzer->codebase,
            $template_result,
            $method_id,
        );
        $param = self::withConditionalsInCallableParamsDecided(
            $statements_analyzer,
            $context,
            $args,
            $function_params,
            $argument_offset,
            $param,
            $template_result,
        );

        if (!$param->type) {
            return;
        }

        $codebase = $statements_analyzer->codebase;

        $static_class_type = $template_result->static_class_type;
        // the arguments of `static<...>` are those of the class the method appears in; a callable object
        // (`object::__invoke`) has no class
        $call_method_id = $method_id !== null && MethodIdentifier::isValidMethodIdReference($method_id)
            ? MethodIdentifier::fromMethodIdReference($method_id)
            : null;
        $declaring_class = $call_method_id !== null
            && $codebase->classlike_storage_provider->has(
                $codebase->classlikes->getUnAliasedName($call_method_id->fq_class_name),
            )
                ? $codebase->methods->getAppearingMethodId($call_method_id)?->fq_class_name
                : null;
        $parent_class = $declaring_class !== null && $call_method_id !== null
            ? $codebase->methods->getParentClassInSignature($call_method_id)
            : null;
        $expand_static = static fn(Union $type, string|TNamedObject|null $static_type, bool $final): Union =>
            $static_type !== null
                ? TypeExpander::expandStatic($codebase, $type, $static_type, $final, $declaring_class)
                : $type;

        $replaced_type = self::getCallableTypeOfClosureArg(
            $statements_analyzer,
            $args,
            $method_id,
            $template_result,
            $argument_offset,
            $arg,
            $param->type,
        );

        // the callable of an imported type alias is what types the closure's params
        if ($replaced_type->hasTypeAlias()) {
            $replaced_type = TypeExpander::expandUnion($codebase, $replaced_type, null, null, null);
        }

        $new_bounds = $template_result->template_types;
        foreach ($template_result->lower_bounds as $k => $template_map) {
            $new_bounds[$k] = [];
            foreach ($template_map as $kk => $lower_bounds) {
                $new_bounds[$k][$kk] = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
                    $lower_bounds,
                    $codebase,
                );

                // nothing was inferred for the template yet: the closure parameter is not `never`
                if ($new_bounds[$k][$kk]->isNever() && isset($template_result->template_types[$k][$kk])) {
                    $new_bounds[$k][$kk] = $template_result->template_types[$k][$kk];
                }
            }
        }
        // `T` of `@template TArray as array<T>` is only known through what `TArray` was given
        foreach ($template_result->lower_bounds as $k => $template_map) {
            foreach ($template_map as $kk => $_) {
                $as_type = $template_result->template_types[$k][$kk] ?? null;

                if (!$as_type || !$as_type->getTemplateTypes()) {
                    continue;
                }

                $bound_template_result = new TemplateResult($template_result->template_types, []);

                TemplateStandinTypeReplacer::replace(
                    $as_type,
                    $bound_template_result,
                    $codebase,
                    $statements_analyzer,
                    $new_bounds[$k][$kk],
                    $argument_offset,
                    $context->self,
                    $context->calling_method_id ?? $context->calling_function_id,
                );

                foreach ($bound_template_result->lower_bounds as $bound_k => $bound_template_map) {
                    foreach ($bound_template_map as $bound_kk => $bound_lower_bounds) {
                        if (!isset($template_result->lower_bounds[$bound_k][$bound_kk])) {
                            $new_bounds[$bound_k][$bound_kk]
                                = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
                                    $bound_lower_bounds,
                                    $codebase,
                                );
                        }
                    }
                }
            }
        }

        $uninferred = [];
        foreach ($template_result->template_types as $k => $template_map) {
            foreach ($template_map as $kk => $template_type) {
                if (($new_bounds[$k][$kk] ?? null) === $template_type) {
                    $uninferred[$k][$kk] = true;
                }
            }
        }

        foreach ($carry_types as $k => $template_map) {
            foreach ($template_map as $kk => $carry_type) {
                $new_bounds[$k][$kk] = $carry_type;
            }
        }

        /** @param array<string, array<string, Union>> $bounds */
        $replace_once = static function (
            Union $type,
            array $bounds,
        ) use (
            $codebase,
            $statements_analyzer,
            $context,
        ): Union {
            $replace_template_result = new TemplateResult($bounds, []);
            // the bounds are in the caller's terms: a caller's `TKey` given to a call of its own class is not the
            // callee's `TKey`
            $replace_template_result->of_receiver = true;

            return TemplateInferredTypeReplacer::replace(
                TemplateStandinTypeReplacer::replace(
                    $type,
                    $replace_template_result,
                    $codebase,
                    $statements_analyzer,
                    null,
                    null,
                    null,
                    $context->calling_method_id ?: $context->calling_function_id,
                ),
                $replace_template_result,
                $codebase,
            );
        };

        $star_inputs = $template_result->star_bindings !== [] ? $template_result->getStarInputs() : null;

        /** @param array<string, array<string, Union>> $bounds */
        $replace = static function (
            Union $type,
            array $bounds,
        ) use (
            $uninferred,
            $template_result,
            $replace_once,
            $star_inputs,
            $codebase,
            $declaring_class,
            $parent_class,
        ): Union {
            if ($star_inputs !== null) {
                $type = TemplateInferredTypeReplacer::replace($type, $star_inputs, $codebase);
            }

            $resolved = [];
            self::resolveUninferredBounds($type, $bounds, $uninferred, $template_result, $resolved, $replace_once);

            $type = $replace_once($type, $bounds);

            // the types of a trait keep `self` and `parent`, which are those of the class using it
            if ($declaring_class !== null) {
                (new ClasslikeReplacer('self', $declaring_class))->traverse($type);
            }

            if ($parent_class !== null) {
                (new ClasslikeReplacer('parent', $parent_class))->traverse($type);
            }

            return $type;
        };

        // a closure param takes the declared types with `static` of the call, as the argument is checked against
        // them, before the bounds, which may hold the `static` of the caller, are put in them
        $replace_static_of_call = static function (
            string|TNamedObject|null $static_type,
            bool $final,
        ) use (
            $uninferred,
            $new_bounds,
            $replaced_type,
            $expand_static,
            $replace,
        ): ?Union {
            $bounds = $new_bounds;
            foreach ($uninferred as $k => $template_map) {
                foreach ($template_map as $kk => $_) {
                    $bounds[$k][$kk] = $expand_static($new_bounds[$k][$kk], $static_type, $final);
                }
            }

            $type = $expand_static($replaced_type, $static_type, $final);

            return $type === $replaced_type && $bounds === $new_bounds ? null : $replace($type, $bounds);
        };

        $untyped_replaced_type = $replace_static_of_call($static_class_type, $template_result->static_class_is_final);
        // a typed param is narrowed to the hint, where `static` is read as the closure's own: it takes the class of the
        // call as final, unless the receiver is a `static` of the closure's class (`$this`, `static::make()`); a
        // generic receiver gives the class without its type arguments, as the argument may be checked against others
        $receiver_is_closure_static = $static_class_type instanceof TNamedObject
            && $static_class_type->is_static
            && $context->self !== null
            && strtolower($static_class_type->value) === strtolower($context->self);
        $typed_replaced_type = $receiver_is_closure_static && !$static_class_type instanceof TGenericObject
            ? $untyped_replaced_type
            : $replace_static_of_call(
                $static_class_type instanceof TGenericObject
                    ? new TNamedObject($static_class_type->value)
                    : $static_class_type,
                true,
            );
        $replaced_type = $replace($replaced_type, $new_bounds);
        $untyped_replaced_type ??= $replaced_type;
        $typed_replaced_type ??= $replaced_type;

        if (!$arg->value instanceof PhpParser\Node\Expr\Array_) {
            self::typeClosureParams(
                $statements_analyzer,
                $args,
                $method_id,
                $context,
                $template_result,
                $argument_offset,
                $arg->value,
                $arg->getDocComment() !== null,
                $untyped_replaced_type,
                $typed_replaced_type,
            );

            return;
        }

        // both are the same unless `static` is in the type
        $typed_closures = $typed_replaced_type === $untyped_replaced_type
            ? []
            : self::getClosuresWithExpectedType(
                $statements_analyzer,
                $context,
                $arg->value,
                $typed_replaced_type,
                $static_class_type,
            );

        foreach (self::getClosuresWithExpectedType(
            $statements_analyzer,
            $context,
            $arg->value,
            $untyped_replaced_type,
            $static_class_type,
        ) as $id => [$closure, $closure_type, $has_docblock]) {
            // the array functions give their callback the elements of their other arguments, not a closure of an array
            self::typeClosureParams(
                $statements_analyzer,
                [],
                null,
                $context,
                $template_result,
                $argument_offset,
                $closure,
                $has_docblock,
                $closure_type,
                $typed_closures[$id][1] ?? $closure_type,
            );
        }
    }

    /**
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @param ?TemplateResult $closure_template_result what handleClosureArg() typed the closure with, if it did
     */
    private static function analyzeArgumentValue(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $function_params,
        ?string $method_id,
        Context $context,
        int $argument_offset,
        PhpParser\Node\Arg $arg,
        ?FunctionLikeParameter $param,
        ?TemplateResult $closure_template_result,
        ?TemplateResult $high_order_template_result,
    ): bool {
        $was_inside_call = $context->inside_call;
        $context->inside_call = true;

        $was_inside_isset = $context->inside_isset;
        $context->inside_isset = false;

        $carry_types = $closure_template_result && $param
            ? self::getCarryTypes($statements_analyzer->codebase, $param, $closure_template_result)
            : [];

        $analyzed = $closure_template_result && $param && $carry_types !== []
            ? self::analyzeClosureWithCarry(
                $statements_analyzer,
                $args,
                $function_params,
                $method_id,
                $context,
                $closure_template_result,
                $argument_offset,
                $arg,
                $param,
                $carry_types,
            )
            : ExpressionAnalyzer::analyze(
                $statements_analyzer,
                $arg->value,
                $context,
                false,
                null,
                $high_order_template_result,
            );

        $context->inside_isset = $was_inside_isset;
        $context->inside_call = $was_inside_call;

        return $analyzed;
    }

    /**
     * Types the closures of an argument by the callable expected and what the arguments before bound its templates to
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @return ?TemplateResult what they were typed with, null when the argument holds none
     */
    private static function typeClosureArg(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $function_params,
        ?string $method_id,
        Context $context,
        ?TemplateResult $template_result,
        int $argument_offset,
        PhpParser\Node\Arg $arg,
        FunctionLikeParameter $param,
    ): ?TemplateResult {
        $holds_closure = $arg->value instanceof PhpParser\Node\Expr\Closure
            || $arg->value instanceof PhpParser\Node\Expr\ArrowFunction
            || ($arg->value instanceof PhpParser\Node\Expr\Array_ && !$arg->unpack && self::holdsClosure($arg->value));

        if (!$holds_closure || $arg->value->getDocComment()) {
            return null;
        }

        $closure_template_result = self::withClassTemplatesOfAConstructor(
            $statements_analyzer,
            $args,
            $function_params,
            $argument_offset,
            $context,
            $template_result ?? new TemplateResult([], []),
        );

        self::handleClosureArg(
            $statements_analyzer,
            $args,
            $function_params,
            $method_id,
            $context,
            $closure_template_result,
            $argument_offset,
            $arg,
            $param,
        );

        return $closure_template_result;
    }

    /**
     * What the other arguments bound the templates to that a callable parameter both takes and returns: the carry of
     * `callable(TCarry, TItem): TCarry`. Those the receiver binds are not inferred by the call.
     *
     * @return array<string, array<string, Union>>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getCarryTypes(
        Codebase $codebase,
        FunctionLikeParameter $param,
        TemplateResult $template_result,
    ): array {
        $carry_types = [];

        foreach ($param->type?->getAtomicTypes() ?? [] as $atomic) {
            if ((!$atomic instanceof TCallable && !$atomic instanceof TClosure) || $atomic->return_type === null) {
                continue;
            }

            $returned_templates = self::getTemplateKeys($atomic->return_type);

            foreach ($atomic->params ?? [] as $callable_param) {
                foreach ($callable_param->type?->getTemplateTypes() ?? [] as $template) {
                    $bounds = $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? [];

                    if ($bounds !== []
                        && isset($returned_templates[$template->param_name . ':' . $template->defining_class])
                        && ($template_result->constructed_class !== null
                            || str_starts_with($template->defining_class, 'fn-'))
                    ) {
                        $carry_types[$template->param_name][$template->defining_class]
                            = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($bounds, $codebase);
                    }
                }
            }
        }

        return $carry_types;
    }

    /**
     * Analyses a closure whose parameter takes what an earlier call of it returned. It is typed by the other arguments
     * first; if it returns something else (`1` for `iterate(0, fn(int $x): int => $x + 1)`), it is analysed again with
     * both types (`0|1`), then with their literals widened (`int`), then with the bound of the template.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @param array<string, array<string, Union>> $carry_types
     */
    private static function analyzeClosureWithCarry(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $function_params,
        ?string $method_id,
        Context $context,
        TemplateResult $template_result,
        int $argument_offset,
        PhpParser\Node\Arg $arg,
        FunctionLikeParameter $param,
        array $carry_types,
    ): bool {
        $type_variable_tracker = $statements_analyzer->type_variable_tracker;
        $analyzer = $statements_analyzer->codebase->analyzer;
        $file_path = $statements_analyzer->getFilePath();
        $mixed_counts_before = $analyzer->getMixedCountsForFile($file_path);
        $vars_in_scope_before = Context::copyVarsWithoutReferences($context->vars_in_scope);

        for ($attempt = 1;; ++$attempt) {
            $bounds_before = $type_variable_tracker->snapshotBounds();
            $edits_before = FileManipulationBuffer::getEdits();

            IssueBuffer::startUnrepeatedRecording();
            $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $arg->value, $context);
            $issues = IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopUnrepeatedRecording();

            $closure_storage = self::getClosureStorage($statements_analyzer, $arg->value);
            $next_carry_types = $analyzed && $attempt <= 3 && $closure_storage !== null
                ? self::getNextCarryTypes(
                    $statements_analyzer,
                    $context,
                    $arg,
                    $argument_offset,
                    $param,
                    $closure_storage,
                    $carry_types,
                    $attempt,
                )
                : $carry_types;

            if ($closure_storage === null || $next_carry_types === $carry_types) {
                foreach ($issues as $issue) {
                    IssueBuffer::bubbleUp($issue);
                }

                return $analyzed;
            }

            // the next analysis makes the edits, writes the variables captured by reference and records the bounds,
            // the mixed counts and the node types again
            $context->vars_in_scope = array_intersect_key($context->vars_in_scope, $vars_in_scope_before);
            foreach ($vars_in_scope_before as $var_id => $type) {
                $context->vars_in_scope[$var_id] = $type;
            }

            $analyzer->setMixedCountsForFile($file_path, $mixed_counts_before);
            FileManipulationBuffer::restoreEdits($edits_before);
            $type_variable_tracker->discardBoundsRecordedBetween($bounds_before);
            $traverser = new PhpParser\NodeTraverser;
            $traverser->addVisitor(new NodeCleanerVisitor($statements_analyzer->node_data));
            $traverser->traverse([$arg->value]);
            ClosureAnalyzer::resetInferredParamTypes($closure_storage);

            $carry_types = $next_carry_types;

            self::handleClosureArg(
                $statements_analyzer,
                $args,
                $function_params,
                $method_id,
                $context,
                $template_result,
                $argument_offset,
                $arg,
                $param,
                $carry_types,
            );
        }
    }

    /**
     * $carry_types, with those that don't hold what the closure returned in the attempt replaced
     *
     * @param int<1, 3> $attempt
     * @param array<string, array<string, Union>> $carry_types
     * @return array<string, array<string, Union>>
     */
    private static function getNextCarryTypes(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Arg $arg,
        int $argument_offset,
        FunctionLikeParameter $param,
        FunctionStorage $closure_storage,
        array $carry_types,
        int $attempt,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $closure_type = $statements_analyzer->node_data->getType($arg->value);
        $closure_atomic = $closure_type?->isSingleAtomic() ? $closure_type->getSingleAtomic() : null;
        $return_type = $closure_atomic instanceof TClosure ? $closure_atomic->return_type : null;
        $contains_type_variable = new ContainsTypeVariableVisitor();

        if ($return_type === null
            || $return_type->hasMixed()
            || $contains_type_variable->isIn($return_type)
            || !array_any(
                $closure_storage->params,
                static fn(FunctionLikeParameter $closure_param): bool => $closure_param->type_inferred,
            )
        ) {
            return $carry_types;
        }

        foreach ($param->type?->getAtomicTypes() ?? [] as $atomic) {
            if ((!$atomic instanceof TCallable && !$atomic instanceof TClosure) || $atomic->return_type === null) {
                continue;
            }

            $templates = [];

            foreach ($atomic->return_type->getTemplateTypes() as $template) {
                $templates[$template->param_name][$template->defining_class] = $template->as;
            }

            $returned = new TemplateResult($templates, []);

            TemplateStandinTypeReplacer::fillTemplateResult(
                $atomic->return_type,
                $returned,
                $codebase,
                $statements_analyzer,
                $return_type,
                $argument_offset,
                $context->self,
                $context->calling_method_id ?? $context->calling_function_id,
            );

            foreach ($templates as $template_name => $bounds_by_class) {
                foreach ($bounds_by_class as $defining_class => $as) {
                    $carry_type = $carry_types[$template_name][$defining_class] ?? null;
                    $returned_bounds = $returned->lower_bounds[$template_name][$defining_class] ?? [];

                    if ($carry_type === null
                        || $returned_bounds === []
                        || $contains_type_variable->isIn($carry_type)
                    ) {
                        continue;
                    }

                    $returned_type = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
                        $returned_bounds,
                        $codebase,
                    );

                    $comparison_result = new TypeComparisonResult();

                    // a type for both would be mixed too where the closure returns mixed
                    if (UnionTypeComparator::isContainedBy(
                        $codebase,
                        $returned_type,
                        $carry_type,
                        false,
                        false,
                        $comparison_result,
                    ) || $comparison_result->type_coerced_from_mixed) {
                        continue;
                    }

                    $next_type = Type::combineUnionTypes($carry_type, $returned_type, $codebase);
                    $next_type = match ($attempt) {
                        1 => $next_type,
                        2 => self::widenCarryType($next_type),
                        3 => $as,
                    };

                    $carry_types[$template_name][$defining_class] = $as->hasTemplate()
                        || UnionTypeComparator::isContainedBy($codebase, $next_type, $as)
                            ? $next_type
                            : $as;
                }
            }
        }

        return $carry_types;
    }

    /**
     * $type for any number of calls: with its literals widened, and no limit to the length of a list that grew
     *
     * @psalm-pure
     */
    private static function widenCarryType(Union $type): Union
    {
        $atomics = [];

        foreach (ClosureAnalyzer::widenLiterals($type)->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                $atomic = $atomic->is_list && array_any(
                    $atomic->properties,
                    static fn(Union $property): bool => $property->possibly_undefined,
                )
                    ? Type::getListAtomic($atomic->getGenericValueType())
                    : $atomic->withItems(
                        array_map(self::widenCarryType(...), $atomic->properties),
                        $atomic->fallback_params,
                    );
            }

            $atomics[] = $atomic;
        }

        return $type->setTypes($atomics);
    }

    private static function getClosureStorage(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $closure,
    ): ?FunctionStorage {
        try {
            return $statements_analyzer->codebase->getClosureStorage(
                $statements_analyzer->getFilePath(),
                self::getClosureId($statements_analyzer, $closure),
            );
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    /**
     * @return lowercase-string
     * @psalm-pure
     */
    private static function getClosureId(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $closure,
    ): string {
        return strtolower($statements_analyzer->getFilePath())
            . ':' . $closure->getLine()
            . ':' . (int)$closure->getAttribute('startFilePos')
            . ':-:closure';
    }

    /**
     * Gives the parameters of a closure the types the callable expected of it has
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param Union $untyped_replaced_type the type expected, for the parameters that declare no type
     * @param Union $typed_replaced_type the type expected, for those that declare one
     */
    public static function typeClosureParams(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        ?string $method_id,
        Context $context,
        TemplateResult $template_result,
        int $argument_offset,
        PhpParser\Node\Expr $closure,
        bool $has_docblock,
        Union $untyped_replaced_type,
        Union $typed_replaced_type,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $closure_storage = self::getClosureStorage($statements_analyzer, $closure);

        if ($closure_storage === null) {
            return;
        }

        // a closure with a docblock is typed by it
        if (!$has_docblock && $closure->getDocComment() === null) {
            self::typeClosureByGenericCallable(
                $statements_analyzer,
                $closure_storage,
                'fn-' . self::getClosureId($statements_analyzer, $closure),
                $untyped_replaced_type,
                $template_result,
            );
        }

        foreach ($closure_storage->params as $closure_param_offset => $param_storage) {
            $param_type_inferred = $param_storage->type_inferred;

            $newly_inferred_type = null;
            $has_different_docblock_type = false;

            if ($param_storage->type && !$param_type_inferred) {
                if ($param_storage->type !== $param_storage->signature_type) {
                    $has_different_docblock_type = true;
                }
            }

            if (!$has_different_docblock_type) {
                // a param declared with a type takes the typed hint also once it was narrowed by an earlier pass (type
                // inferred), as the closure's storage is shared by every class using a trait it is in
                $hint_type = $param_storage->signature_type !== null ? $typed_replaced_type : $untyped_replaced_type;

                foreach ($hint_type->getAtomicTypes() as $replaced_type_part) {
                    // a generic callable takes any type its templates allow: it types no parameter of the closure
                    if (($replaced_type_part instanceof TCallable
                            || $replaced_type_part instanceof TClosure)
                        && $replaced_type_part->templates === null
                    ) {
                        $replaced_param_type = self::getTypePassedToParam(
                            $codebase,
                            $replaced_type_part->params ?? [],
                            $closure_param_offset,
                            $param_storage->is_variadic,
                        );

                        if ($replaced_param_type !== null) {
                            // A class template inferred at a construction site is
                            // carried as a type variable (e.g. `` `_0 ``). When it
                            // reaches an untyped closure parameter, resolve it to
                            // every value that flowed into it: the closure body is
                            // a separate function-like where the bare variable
                            // would otherwise be treated as neither array nor
                            // object.
                            //
                            // A variable minted for an empty construction stands
                            // for `never` so far; a parameter typed by the closure
                            // itself keeps that type rather than being reported as
                            // paradoxical for a collection nothing has filled yet,
                            // so such a variable is left live for a typed parameter
                            // (the containment below then records a bound on it and
                            // keeps the declared type).
                            $type_variable_resolver = new TypeVariableResolver(
                                $codebase,
                                false,
                                $param_storage->type !== null && !$param_type_inferred,
                                construction_site_only: false,
                            );
                            $type_variable_resolver->traverse($replaced_param_type);

                            if ($replaced_param_type->hasTemplate()) {
                                $replaced_param_type = TypeExpander::expandUnion(
                                    $codebase,
                                    self::replaceTemplatesOutOfScopeByTheirBound(
                                        $replaced_param_type,
                                        $statements_analyzer->getTemplateTypeMapInScope(),
                                        $codebase,
                                    ),
                                    null,
                                    null,
                                    null,
                                    true,
                                    false,
                                    false,
                                    true,
                                );
                            }

                            // a callable never called with this argument (as `Err<E>`, a `Result<never, E>`, calls its
                            // callback for an `Ok`) says nothing about the type the closure takes: it narrows neither a
                            // declared type nor one inferred for another receiver of the call
                            if ($replaced_param_type->isNever() && $param_storage->type !== null) {
                                continue;
                            }

                            if ($param_storage->type && !$param_type_inferred) {
                                $param_comparison_result = new TypeComparisonResult();

                                $type_match_found = UnionTypeComparator::isContainedBy(
                                    $codebase,
                                    $replaced_param_type,
                                    $param_storage->type,
                                    false,
                                    false,
                                    $param_comparison_result,
                                );

                                if (!$type_match_found) {
                                    continue;
                                }

                                if ($param_comparison_result->type_variable_lower_bounds
                                    || $param_comparison_result->type_variable_upper_bounds
                                ) {
                                    // a containment that recorded type-variable bounds is
                                    // provisional, not definitive: keep the declared type
                                    continue;
                                }
                            } elseif ($param_storage->signature_type
                                && !UnionTypeComparator::isContainedBy(
                                    $codebase,
                                    $replaced_param_type,
                                    $param_storage->signature_type,
                                )
                            ) {
                                // a type inferred for another receiver of the call (a member of an intersection) is
                                // not replaced by one the parameter's declared type doesn't accept
                                continue;
                            }

                            $newly_inferred_type = Type::combineUnionTypes(
                                $newly_inferred_type,
                                $replaced_param_type,
                                $codebase,
                            );
                        }
                    }
                }
            }

            if ($newly_inferred_type && $method_id === 'array_map') {
                $newly_inferred_type = self::getArrayMapElementType(
                    $statements_analyzer,
                    $args,
                    $closure_param_offset,
                    $param_storage,
                    $newly_inferred_type,
                );
            }

            if ($newly_inferred_type) {
                // a closure may also be called without the argument elsewhere: a parameter defaulting to null keeps it
                if ($param_storage->default_type instanceof Union
                    && $param_storage->default_type->isNull()
                    && !$newly_inferred_type->isNullable()
                    && !$newly_inferred_type->hasMixed()
                ) {
                    $newly_inferred_type = Type::combineUnionTypes(
                        $newly_inferred_type,
                        Type::getNull(),
                        $codebase,
                    );
                }

                // PHP checks or coerces what a declared type takes: a string is no longer an int there, unless the
                // declared type accepts ints
                $param_storage->type = $newly_inferred_type->from_array_key
                    && $param_storage->signature_type !== null
                    && !$param_storage->signature_type->hasInt()
                    && !$param_storage->signature_type->hasMixed()
                        ? $newly_inferred_type->setProperties(['from_array_key' => false])
                        : $newly_inferred_type;
                $param_storage->type_inferred = true;
            }

            $element_array = $args[1 - $argument_offset] ?? null;

            if ($method_id === 'array_map') {
                self::taintArrayMapClosureParam(
                    $statements_analyzer,
                    $context,
                    $args,
                    $closure_param_offset,
                    $param_storage,
                );
            } elseif ($element_array !== null && in_array($method_id, self::ARRAY_FILTERLIKE, true)) {
                self::taintClosureParamWithArrayElements(
                    $statements_analyzer,
                    $element_array->value,
                    $param_storage,
                    null,
                    // array_find(), array_find_key(), array_any() and array_all() pass the key second
                    $closure_param_offset === 1 && $method_id !== 'array_filter',
                );
            }
        }
    }

    /**
     * What a callable called with arguments of `$params` passes to its parameter at `$offset`: a variadic one takes
     * all the arguments left
     *
     * @param list<FunctionLikeParameter> $params
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getTypePassedToParam(
        Codebase $codebase,
        array $params,
        int $offset,
        bool $is_variadic,
    ): ?Union {
        $type = CallableTemplates::getParamAt($params, $offset)?->type;

        if ($type === null || !$is_variadic) {
            return $type;
        }

        foreach (array_slice($params, $offset + 1) as $param) {
            if ($param->type === null) {
                return null;
            }

            $type = Type::combineUnionTypes($type, $param->type, $codebase);
        }

        return $type;
    }

    /**
     * The closure is in the caller's scope: a template of the caller stays, one of the callee is read as its bound
     *
     * @param array<string, array<string, Union>> $caller_template_types
     */
    private static function replaceTemplatesOutOfScopeByTheirBound(
        Union $type,
        array $caller_template_types,
        Codebase $codebase,
    ): Union {
        while (true) {
            $bounds = [];
            foreach ($type->getTemplateTypes() as $template_type) {
                if (!isset($caller_template_types[$template_type->param_name][$template_type->defining_class])) {
                    $bounds[$template_type->param_name][$template_type->defining_class] = $template_type->as;
                }
            }

            if ($bounds === []) {
                return $type;
            }

            $replaced = TemplateInferredTypeReplacer::replace($type, new TemplateResult([], $bounds), $codebase);

            if ($replaced->getId() === $type->getId()) {
                return $type;
            }

            $type = $replaced;
        }
    }

    /**
     * Whether the parameter of the callback of array_map() takes the elements of other arrays than the one at its
     * position: a variadic one those of the next arrays, and any those of the arrays of an unpacked argument
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-mutation-free
     */
    private static function takesElementsOfSeveralArrays(
        array $args,
        int $param_offset,
        FunctionLikeParameter $param_storage,
    ): bool {
        if ($param_storage->is_variadic && count($args) > $param_offset + 2) {
            return true;
        }

        return array_any(
            $param_storage->is_variadic ? $args : array_slice($args, 0, $param_offset + 2),
            static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack,
        );
    }

    /**
     * The type of what a parameter of the callback of array_map() takes from several arrays (see
     * takesElementsOfSeveralArrays()), if it is known and the parameter accepts it
     *
     * @param array<int, PhpParser\Node\Arg> $args
     */
    private static function getElementTypeOfSeveralArrays(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        int $param_offset,
        FunctionLikeParameter $param_storage,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;
        $element_type = null;

        foreach ($args as $i => $arg) {
            if ($i === 0
                || (!$param_storage->is_variadic && $i > $param_offset + 1)
                || (!$arg->unpack && $i < $param_offset + 1)
            ) {
                continue;
            }

            $type = $statements_analyzer->node_data->getType($arg->value);

            foreach ($arg->unpack ? [0, 1] : [0] as $_) {
                $type = $type !== null && $type->isSingleAtomic()
                    ? ArrayType::infer($type->getSingleAtomic())?->value
                    : null;
            }

            if ($type === null) {
                return null;
            }

            $element_type = Type::combineUnionTypes($element_type, $type, $codebase);
        }

        return $element_type === null
            || ($param_storage->signature_type
                && !UnionTypeComparator::isContainedBy($codebase, $element_type, $param_storage->signature_type))
            || ($param_storage->type
                && !UnionTypeComparator::isContainedBy($codebase, $element_type, $param_storage->type))
            ? null
            : $element_type;
    }

    /**
     * array_map() gives each parameter of its callback the elements of the array after it in the call: a variadic one,
     * those of the arrays from it on. The values of an unpacked array are the arrays from its position on.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     */
    private static function taintArrayMapClosureParam(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
        int $param_offset,
        FunctionLikeParameter $param_storage,
    ): void {
        foreach ($args as $i => $arg) {
            if ($i === 0) {
                continue;
            }

            if ($arg->unpack) {
                if ($i <= $param_offset + 1 || $param_storage->is_variadic) {
                    self::addNodesToClosureParam(
                        $statements_analyzer,
                        $param_storage,
                        RekeyedArrayTaints::getElementNodesOfUnpacked($statements_analyzer, $arg),
                        'arrayvalue-assignment-' . DataFlowGraph::INTEGER_KEY,
                    );
                }
            } elseif ($param_storage->is_variadic) {
                if ($i > $param_offset) {
                    $element_type = Type::getMixed();
                    $key_type = Type::getMixed();
                    ArrayFetchAnalyzer::taintArrayFetch(
                        $statements_analyzer,
                        $arg->value,
                        null,
                        $element_type,
                        $key_type,
                    );
                    self::addNodesToClosureParam(
                        $statements_analyzer,
                        $param_storage,
                        $element_type->parent_nodes,
                        'arrayvalue-assignment-\'' . ($i - 1 - $param_offset) . '\'',
                    );
                }
            } elseif ($i === $param_offset + 1) {
                self::taintClosureParamWithArrayElements(
                    $statements_analyzer,
                    $arg->value,
                    $param_storage,
                    ArrayMapReturnTypeProvider::getElementMarker($statements_analyzer, $context, $args),
                );
            }
        }
    }

    /**
     * @param array<string, DataFlowNode> $nodes
     * @param string $variadic_path_type the type of the paths into the array of a variadic parameter
     */
    private static function addNodesToClosureParam(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeParameter $param_storage,
        array $nodes,
        string $variadic_path_type,
    ): void {
        if ($nodes === []) {
            return;
        }

        if ($param_storage->type && !$param_storage->is_variadic) {
            $param_storage->type = $param_storage->type->addParentNodes($nodes);

            return;
        }

        if (!$param_storage->location || !$graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
            return;
        }

        // see FunctionLikeAnalyzer::processParams()
        $param_node = DataFlowNode::getForAssignment('$' . $param_storage->name, $param_storage->location);
        $graph->addNode($param_node);

        foreach ($nodes as $node) {
            $graph->addPath($node, $param_node, $param_storage->is_variadic ? $variadic_path_type : '=');
        }
    }

    /**
     * The `as` type of a template inferred from nothing is in the callee's terms, and takes the bounds of the templates
     * it names before $type takes it. One with the receiver's bindings already only takes those of the function-like
     * templates: the class templates it names are the caller's.
     *
     * @param array<string, array<string, Union>> $bounds
     * @param array<string, array<string, true>> $uninferred
     * @param array<string, array<string, true>> $resolved
     * @param callable(Union, array<string, array<string, Union>>): Union $replace_once
     */
    private static function resolveUninferredBounds(
        Union $type,
        array &$bounds,
        array $uninferred,
        TemplateResult $template_result,
        array &$resolved,
        callable $replace_once,
    ): void {
        $collector = new TemplateTypeCollector(true);
        $collector->traverseArray($type->getAtomicTypes());

        foreach ($collector->getTemplateTypes() as $template) {
            $k = $template->param_name;
            $kk = $template->defining_class;

            if (!isset($uninferred[$k][$kk]) || isset($resolved[$k][$kk])) {
                continue;
            }

            $resolved[$k][$kk] = true;

            self::resolveUninferredBounds(
                $bounds[$k][$kk],
                $bounds,
                $uninferred,
                $template_result,
                $resolved,
                $replace_once,
            );

            $as_bounds = $bounds;
            if ($template_result->boundHasReceiverBindings($template)) {
                foreach ($bounds as $as_k => $template_map) {
                    foreach ($template_map as $defining_id => $_) {
                        if (!str_starts_with($defining_id, 'fn-')) {
                            unset($as_bounds[$as_k][$defining_id]);
                        }
                    }
                }
            }

            $bounds[$k][$kk] = $replace_once($bounds[$k][$kk], $as_bounds);
        }
    }

    /**
     * The parameter of the closure array_map() or a function like array_filter() is given takes the elements of the
     * array: through its type, or, if it has none to hold them, through the node the closure assigns it from. With
     * $element_marker, each with its own key (see ArrayMapReturnTypeProvider::getElementMarker()). With $is_key,
     * it takes their keys instead.
     */
    private static function taintClosureParamWithArrayElements(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $array,
        FunctionLikeParameter $param_storage,
        ?string $element_marker,
        bool $is_key = false,
    ): void {
        if (!$param_storage->type
            && (!$param_storage->location || !$statements_analyzer->getDataFlowGraphWithSuppressed())
        ) {
            return;
        }

        $value_type = !$is_key && $param_storage->type ? $param_storage->type : Type::getMixed();
        $key_type = $is_key && $param_storage->type ? $param_storage->type : Type::getMixed();

        ArrayFetchAnalyzer::taintArrayFetch(
            $statements_analyzer,
            $array,
            null,
            $value_type,
            $key_type,
            foreach_marker: $element_marker,
        );

        $element_type = $is_key ? $key_type : $value_type;

        if ($param_storage->type) {
            $param_storage->type = $element_type;
        } else {
            self::addNodesToClosureParam($statements_analyzer, $param_storage, $element_type->parent_nodes, '=');
        }
    }

    /**
     * Resolves `@param-closure-this` against the call site and stamps the resolved type as
     * a PHP-Parser node attribute on the Closure/ArrowFunction so ClosureAnalyzer can bind
     * `$this` inside the closure body.
     */
    private static function applyParamClosureThisHint(
        StatementsAnalyzer $statements_analyzer,
        ?string $method_id,
        Context $context,
        TemplateResult $template_result,
        PhpParser\Node\Arg $arg,
        FunctionLikeParameter $param,
    ): void {
        if (!$param->closure_this_type) {
            return;
        }

        $codebase = $statements_analyzer->codebase;

        $self_fq_class_name = $context->self;
        $static_fq_class_name = null;
        $parent_fq_class_name = null;
        $static_class_is_final = false;

        if ($method_id !== null && MethodIdentifier::isValidMethodIdReference($method_id)) {
            $called_method_id = MethodIdentifier::fromMethodIdReference($method_id);
            $called_class = $called_method_id->fq_class_name;

            $static_fq_class_name = $called_class;
            $self_fq_class_name = $called_class;

            if ($codebase->classlike_storage_provider->has($called_class)) {
                $called_class_storage = $codebase->classlike_storage_provider->get($called_class);
                $static_class_is_final = $called_class_storage->final;

                // `self` is the class where the method appears. For a trait, that is
                // its consuming class; for normal inheritance, it is the declaring class.
                $declaring_method_id = $codebase->methods->getDeclaringMethodId($called_method_id);

                if ($declaring_method_id !== null) {
                    $self_fq_class_name = $declaring_method_id->fq_class_name;

                    $appearing_method_id = $codebase->methods->getAppearingMethodId($called_method_id);

                    if ($appearing_method_id !== null && $declaring_method_id !== $appearing_method_id) {
                        $self_fq_class_name = $appearing_method_id->fq_class_name;
                    }
                }
            }
        }

        if ($self_fq_class_name !== null
            && $codebase->classlike_storage_provider->has($self_fq_class_name)
        ) {
            $parent_fq_class_name = $codebase->classlike_storage_provider->get($self_fq_class_name)
                ->parent_class;
        }

        $closure_this_type = $param->closure_this_type;

        if ($template_result->lower_bounds || $template_result->template_types) {
            $closure_this_type = TemplateStandinTypeReplacer::replace(
                $closure_this_type,
                $template_result,
                $codebase,
                $statements_analyzer,
                null,
                null,
                $context->self,
                $context->calling_method_id ?? $context->calling_function_id,
            );

            $closure_this_type = TemplateInferredTypeReplacer::replace(
                $closure_this_type,
                $template_result,
                $codebase,
            );
        }

        $static_type = $static_fq_class_name !== null
            ? new TNamedObject($static_fq_class_name, true, $static_class_is_final)
            : null;

        $closure_this_type = TypeExpander::expandUnion(
            $codebase,
            $closure_this_type,
            $self_fq_class_name,
            $static_type,
            $parent_fq_class_name,
            true,
            false,
            $static_class_is_final,
            true,
        );

        $arg->value->setAttribute('psalm-closure-this-type', $closure_this_type);
    }

    /**
     * The offset of the parameter named $name, or of the variadic one if it collects it. Reports the name of no
     * parameter, and one that was given already.
     *
     * @param PhpParser\Node\Arg|PhpParser\Node\Identifier $named_by
     * @param array<int, FunctionLikeParameter> $function_params
     * @param array<string, true> $matched_args the names given already
     */
    private static function getParamOffsetOfNamedArg(
        StatementsAnalyzer $statements_analyzer,
        string $name,
        PhpParser\Node $named_by,
        array $function_params,
        bool $variadic_collects_named_args,
        array &$matched_args,
        string $callee,
        string $method_id,
    ): ?int {
        foreach ($function_params as $offset => $param) {
            // the variadic parameter of most native functions collects no named arguments
            if ($param->is_variadic ? !$variadic_collects_named_args : $param->name !== $name) {
                continue;
            }

            if ($param->name === $name) {
                if (isset($matched_args[$name])) {
                    IssueBuffer::maybeAdd(
                        new InvalidNamedArgument(
                            'Parameter $' . $name . ' has already been used in ' . $callee,
                            new CodeLocation($statements_analyzer, $named_by),
                            $method_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $matched_args[$name] = true;
            }

            return $offset;
        }

        IssueBuffer::maybeAdd(
            new InvalidNamedArgument(
                'Parameter $' . $name . ' does not exist on function ' . $callee,
                new CodeLocation($statements_analyzer, $named_by),
                $method_id,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        return null;
    }

    /**
     * @param array<int, FunctionLikeParameter> $function_params
     * @return array<string, array<string, string>> see TemplateResult::$templates_of_one_param
     * @psalm-capabilities read-props
     */
    private static function getTemplatesOfOneParam(FunctionLikeStorage $function_storage, array $function_params): array
    {
        $templates = [];

        foreach ($function_params as $offset => $param) {
            $param_template = $param->type !== null ? self::getGeneratedTemplate($param->type) : null;

            if ($param_template === null
                || $param->is_variadic
                || !$param_template->as->isSingleAtomic()
            ) {
                continue;
            }

            $template = $param_template->as->getSingleAtomic();

            // a template of the class is also the type of what the object holds
            if (!$template instanceof TTemplateParam || $template->defining_class !== $param_template->defining_class) {
                continue;
            }

            $collector = new TemplateTypeCollector(true);

            foreach ($function_params as $other_offset => $other_param) {
                if ($other_offset !== $offset && $other_param->type !== null) {
                    $collector->traverse($other_param->type);
                }
            }

            // an argument for a `class-string<U>` gives a type to the `T` of `@template U of T`
            foreach ($function_storage->template_types ?? [] as $template_name => $bounds) {
                if ($template_name !== $param_template->param_name) {
                    foreach ($bounds as $bound) {
                        $collector->traverse($bound);
                    }
                }
            }

            if ($function_storage instanceof MethodStorage && $function_storage->if_this_is_type !== null) {
                $collector->traverse($function_storage->if_this_is_type);
            }

            if (!array_any(
                $collector->getTemplateTypes(),
                static fn(TTemplateParam $other_template): bool
                    => $other_template->param_name === $template->param_name
                        && $other_template->defining_class === $template->defining_class,
            )) {
                $templates[$param_template->param_name][$param_template->defining_class] = $template->param_name;
            }
        }

        return $templates;
    }

    /**
     * The template a conditional return type reads a parameter of this type through
     *
     * @psalm-pure
     */
    private static function getGeneratedTemplate(Union $param_type): ?TTemplateParam
    {
        $param_template = $param_type->isSingleAtomic() ? $param_type->getSingleAtomic() : null;

        return $param_template instanceof TTemplateParam
            && str_starts_with($param_template->param_name, 'TGeneratedFromParam')
            ? $param_template
            : null;
    }

    /**
     * @param   list<PhpParser\Node\Arg>  $args
     * @param   array<int,FunctionLikeParameter>        $function_params
     * @param   ?ClassLikeStorage $called_class_storage the class the method is called on, null if `$method_id` has it
     * @psalm-suppress ComplexMethod there's just not much that can be done about this
     */
    public static function checkArgumentsMatch(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        string|MethodIdentifier|null $method_id,
        array $function_params,
        ?FunctionLikeStorage $function_storage,
        ?ClassLikeStorage $class_storage,
        TemplateResult $template_result,
        CodeLocation $code_location,
        Context $context,
        bool $static_is_called_class = false,
        ?ClassLikeStorage $called_class_storage = null,
    ): void {
        $method_id_string = (string) $method_id;
        $in_call_map = $method_id instanceof MethodIdentifier
            ? Methods::isInCallMap($statements_analyzer->getCodebase()->classlike_storage_provider, $method_id)
            : $method_id && InternalCallMapHandler::inCallMap($method_id_string);

        $variadic_collects_named_args = !$in_call_map
            || isset(self::NATIVE_VARIADICS_WITH_NAMED_ARGS[strtolower($method_id_string)]);

        $cased_method_id = $method_id_string;

        $is_variadic = false;

        $fq_class_name = null;

        $codebase = $statements_analyzer->codebase;

        $specialize_taint = !$function_storage || TaintFlowGraph::isCallSpecialized(
            $statements_analyzer->getTaintFlowGraphWithSuppressed(),
            $codebase,
            $function_storage,
            $code_location,
        );

        if ($method_id) {
            if ($method_id instanceof MethodIdentifier) {
                $fq_class_name = $method_id->fq_class_name;
            }

            if ($function_storage) {
                $is_variadic = $function_storage->variadic;
            } elseif ($method_id instanceof MethodIdentifier) {
                $is_variadic = $codebase->methods->isVariadic($method_id);
            }
        }

        if ($method_id instanceof MethodIdentifier) {
            $cased_method_id = $codebase->methods->getCasedMethodId($method_id);
        } elseif ($function_storage) {
            $cased_method_id = $function_storage->cased_name;
        }

        // the arguments are analysed already, and these calls are insecure whatever their types
        if ($method_id !== null && $method_id !== '') {
            InsecureCallAnalyzer::analyze($statements_analyzer, $method_id, $args, $function_params, $code_location);
        }

        if (is_string($method_id) && in_array(strtolower($method_id), self::ARRAY_USER_COMPARE, true)) {
            $function_params = ArrayFunctionArgumentsAnalyzer::acceptUserCompareCallables(
                $statements_analyzer,
                strtolower($method_id),
                $args,
                $function_params,
            );
        }

        $calling_class_storage = $called_class_storage ?? $class_storage;

        $static_fq_class_name = $called_class_storage->name ?? $fq_class_name;
        $self_fq_class_name = $fq_class_name;

        if ($method_id instanceof MethodIdentifier) {
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

            if ($declaring_method_id && (string)$declaring_method_id !== $method_id_string) {
                $self_fq_class_name = $declaring_method_id->fq_class_name;
                $class_storage = $codebase->classlike_storage_provider->get($self_fq_class_name);
            }

            $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

            if ($appearing_method_id && $declaring_method_id !== $appearing_method_id) {
                $self_fq_class_name = $appearing_method_id->fq_class_name;
            }
        }

        $is_variadic = $is_variadic
            || array_any($function_params, static fn(FunctionLikeParameter $param): bool => $param->is_variadic);

        $has_packed_var = array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack);
        // the arguments bound by position: the same for each named argument, as PHP rejects a positional argument
        // after a named one; unknown after an unpack that may have integer keys it isn't known to have
        $positional_arguments = 0;

        foreach ($args as $arg) {
            if ($arg->unpack) {
                $unpacked_positional_arguments = self::getUnpackedPositionalCount($statements_analyzer, $arg);
                $positional_arguments = $positional_arguments === null || $unpacked_positional_arguments === null
                    ? null
                    : $positional_arguments + $unpacked_positional_arguments;
            } elseif (!$arg->name && $positional_arguments !== null) {
                $positional_arguments++;
            }
        }

        $last_param = $function_params !== []
            ? $function_params[count($function_params) - 1]
            : null;

        $class_generic_params = [];

        // what replaces the templates in the types of the parameters: a template of the function itself that an
        // argument outside its bound gave is not replaced, as the bound is compared with the argument then. Nor is
        // one that a type variable gave: the variable fits the bound only by taking it as an upper bound, which
        // checking the argument records. A template with a lower bound is replaced by its join with what the
        // arguments gave it, which is what the call infers
        $param_class_generic_params = [];
        $joined_lower_bounds = TemplateLowerBoundInference::preview(
            $codebase,
            $template_result,
            $method_id === null ? null : (string) $method_id,
        )->lower_bounds;

        foreach ($joined_lower_bounds as $template_name => $type_map) {
            foreach ($type_map as $class => $lower_bounds) {
                if (count($lower_bounds) !== 1) {
                    continue;
                }

                $lower_bound_type = reset($lower_bounds)->type;

                // an argument holding a template of the function has the caller's (a recursive call) or a leaked one:
                // in the types of the parameters it would be taken for the template to infer, so it is inferred again
                if (str_starts_with($class, 'fn-') && self::namesATemplateOf($lower_bound_type, $class)) {
                    continue;
                }

                $class_generic_params[$template_name][$class] = $lower_bound_type;

                $template_bound = $function_storage->template_types[$template_name][$class] ?? null;
                $bound_comparison = new TypeComparisonResult();

                if ($template_bound === null
                    || (UnionTypeComparator::isContainedBy(
                        $codebase,
                        $lower_bound_type,
                        $template_bound,
                        false,
                        false,
                        $bound_comparison,
                    )
                        && !$bound_comparison->type_variable_lower_bounds
                        && !$bound_comparison->type_variable_upper_bounds)
                ) {
                    $param_class_generic_params[$template_name][$class] = $lower_bound_type;
                }
            }
        }

        $template_result->conditional_return_context = $function_storage->return_type ?? null;
        $template_result->templates_of_one_param = $function_storage !== null
            ? self::getTemplatesOfOneParam($function_storage, $function_params)
            : [];

        // the receiver's bindings and `static`, which closure typing reads from it too
        $call_template_result = $template_result;

        if ($function_storage) {
            $template_result = self::getProvisionalTemplateResultForFunctionLike(
                $statements_analyzer,
                $codebase,
                $context,
                $class_storage,
                $self_fq_class_name,
                $calling_class_storage,
                $function_storage,
                $class_generic_params,
                $template_result,
                $args,
                $function_params,
            );
        }

        /**
         * The parameters each argument is checked against, keyed by their offset
         *
         * @var array<int, non-empty-array<int, FunctionLikeParameter>>
         */
        $arg_function_params = [];
        // the parameters given a value, by name, and the names the variadic parameter collected
        $matched_args = [];
        $named_args_was_used = false;

        // the parameter each argument starts at: an unpacked list of known length consumes several parameters
        $param_offsets = [];
        // whether no unpacked argument of unknown length comes before the argument
        $param_offsets_known = [];
        $next_param_offset = 0;
        $offsets_known = true;

        foreach ($args as $argument_offset => $arg) {
            if ($named_args_was_used && !$arg->name) {
                IssueBuffer::maybeAdd(
                    new InvalidNamedArgument(
                        'Cannot use positional argument after named argument',
                        new CodeLocation($statements_analyzer, $arg),
                        $method_id_string,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $param_offsets[$argument_offset] = $next_param_offset;
            $param_offsets_known[$argument_offset] = $offsets_known;

            if ($arg->unpack) {
                [$unpacked_names, $unpacked_count, $count_is_exact]
                    = self::getUnpackedShape($statements_analyzer, $arg);
                $offsets_known = $offsets_known && $unpacked_count !== null && $count_is_exact;
                $next_param_offset += $unpacked_count ?? 0;

                $param_offset = $param_offsets[$argument_offset];
                $unpacked_params = self::getParamsOfUnpackedArg(
                    $args,
                    $function_params,
                    $param_offset,
                    $param_offsets_known[$argument_offset],
                    $unpacked_names,
                    $unpacked_count,
                );

                if ($unpacked_params !== []) {
                    $arg_function_params[$argument_offset] = $unpacked_params;
                }

                if (($arg_value_type = $statements_analyzer->node_data->getType($arg->value))
                    && $arg_value_type->hasArray()) {
                    /**
                     * @var TArray|TKeyedArray
                     */
                    $array_type = $arg_value_type->getArray();

                    if ($array_type instanceof TKeyedArray) {
                        if ($arg_value_type->isSingleAtomic()) {
                            $position = $param_offsets_known[$argument_offset] ? $param_offset : null;
                            $has_name = false;

                            foreach ($array_type->properties as $key => $property) {
                                if ($property->possibly_undefined) {
                                    $position = null;
                                } elseif (is_string($key)) {
                                    $has_name = true;
                                } elseif ($has_name) {
                                    // only the keys of a literal are known to be in the order of the shape
                                    if ($arg->value instanceof PhpParser\Node\Expr\Array_
                                        && !array_any(
                                            $arg->value->items,
                                            static fn(PhpParser\Node\ArrayItem $item): bool => $item->unpack,
                                        )
                                    ) {
                                        IssueBuffer::maybeAdd(
                                            new InvalidNamedArgument(
                                                'Cannot use positional argument after named argument',
                                                new CodeLocation($statements_analyzer, $arg),
                                                $method_id_string,
                                            ),
                                            $statements_analyzer->getSuppressedIssues(),
                                        );
                                    }

                                    break;
                                } elseif ($position !== null
                                    && isset($function_params[$position])
                                    && !$function_params[$position]->is_variadic
                                ) {
                                    // a later name cannot give this parameter another value
                                    $matched_args[$function_params[$position++]->name] = true;
                                }
                            }
                        }

                        $array_type = $array_type->getGenericArrayType();
                        $key_types = $array_type->type_params[0]->getAtomicTypes();

                        foreach ($key_types as $key_type) {
                            if (!$key_type instanceof TLiteralString) {
                                continue;
                            }

                            self::getParamOffsetOfNamedArg(
                                $statements_analyzer,
                                $key_type->value,
                                $arg,
                                $function_params,
                                // NamedArgumentNotAllowed reports the keys where no named argument is allowed
                                $variadic_collects_named_args
                                    || !($function_storage?->allowsNamedArguments() ?? true),
                                $matched_args,
                                $cased_method_id ?: $method_id_string,
                                $method_id_string,
                            );
                        }
                    }
                }
            } elseif ($arg->name) {
                $named_args_was_used = true;

                $candidate_offset = self::getParamOffsetOfNamedArg(
                    $statements_analyzer,
                    $arg->name->name,
                    $arg->name,
                    $function_params,
                    $variadic_collects_named_args,
                    $matched_args,
                    $cased_method_id ?: $method_id_string,
                    $method_id_string,
                );

                if ($candidate_offset !== null) {
                    // like a positional argument, one collected by the variadic parameter is numbered after
                    // the arguments before it
                    $param_offset = $function_params[$candidate_offset]->is_variadic
                        ? max($candidate_offset, $param_offsets[$argument_offset])
                        : $candidate_offset;
                    $arg_function_params[$argument_offset] = [$param_offset => $function_params[$candidate_offset]];
                }
            } else {
                $param = $function_params[$next_param_offset] ?? ($last_param?->is_variadic ? $last_param : null);

                if ($param) {
                    $arg_function_params[$argument_offset] = [$next_param_offset => $param];

                    // named arguments collected by the variadic parameter are not duplicates of positional ones
                    if (!$param->is_variadic) {
                        $matched_args[$param->name] = true;
                    }
                }

                $next_param_offset++;
            }
        }

        // an unpacked argument may pass any of the parameters left
        if (!$has_packed_var) {
            $given_params = [];

            foreach ($arg_function_params as $params) {
                $given_params += $params;
            }

            foreach (array_diff_key($function_params, $given_params) as $i => $function_param) {
                if (!$function_param->type?->hasTemplate()) {
                    continue;
                }

                $default_type = $function_param->resolveDefaultType($codebase->classlikes, $statements_analyzer);

                if ($default_type?->hasLiteralValue()) {
                    ArgumentAnalyzer::checkArgumentMatches(
                        $statements_analyzer,
                        $cased_method_id,
                        $method_id instanceof MethodIdentifier ? $method_id : null,
                        $self_fq_class_name,
                        $static_fq_class_name,
                        $code_location,
                        $function_storage,
                        $function_param,
                        $i,
                        $i,
                        $function_storage?->allowsNamedArguments() ?? true,
                        new VirtualArg(
                            StubsGenerator::getExpressionFromType($default_type),
                        ),
                        $default_type,
                        $context,
                        $param_class_generic_params,
                        $template_result,
                        $specialize_taint,
                        $in_call_map,
                        $positional_arguments,
                        $static_is_called_class,
                    );
                }
            }
        }

        $postponed_by_ref_offsets = $method_id === 'extract' || $template_result === null
            ? []
            : self::getByRefOffsetsReadingLaterParams($template_result, $arg_function_params, $function_params);

        $handle_by_ref_arg = static fn(int $argument_offset): ?bool => self::handlePossiblyMatchingByRefParam(
            $statements_analyzer,
            $method_id_string,
            $cased_method_id,
            $arg_function_params[$argument_offset],
            $param_offsets_known[$argument_offset],
            $function_params,
            $args[$argument_offset],
            $context,
            $template_result,
            $method_id instanceof MethodIdentifier ? $method_id : null,
            $self_fq_class_name,
            $in_call_map ? null : $function_storage,
            $code_location,
            $specialize_taint,
            $args,
        );

        // the type of what `$matches` takes depends on the flags after it
        $checked_args = ($method_id === 'preg_match_all' || $method_id === 'preg_match') && count($args) > 3
            ? array_reverse($args, true)
            : $args;

        foreach ($checked_args as $argument_offset => $arg) {
            if (!isset($arg_function_params[$argument_offset])) {
                continue;
            }

            $first_param_offset = array_key_first($arg_function_params[$argument_offset]);

            if ($arg_function_params[$argument_offset][$first_param_offset]->by_ref
                && $method_id !== 'extract'
                && !isset($postponed_by_ref_offsets[$argument_offset])
                && $handle_by_ref_arg($argument_offset) === false
            ) {
                continue;
            }

            $arg_value_type = $statements_analyzer->node_data->getType($arg->value);

            // the docblock in front of the argument also covers what the check of the argument reports
            $argument_suppressed_issues = ExpressionAnalyzer::$has_argument_docblocks
                ? ExpressionAnalyzer::addDocblockSuppressions($statements_analyzer, $arg->value)
                : [];

            foreach ($arg_function_params[$argument_offset] as $param_offset => $function_param) {
                $checked_param = $arg->unpack
                    ? $function_param
                    : self::withConditionalsInCallableParamsDecided(
                        $statements_analyzer,
                        $context,
                        $args,
                        $function_params,
                        $argument_offset,
                        $function_param,
                        $call_template_result,
                        // a closure narrower than a `mixed` branch is reported as coerced from it, as undecided
                        false,
                    );

                ArgumentAnalyzer::checkArgumentMatches(
                    $statements_analyzer,
                    $cased_method_id,
                    $method_id instanceof MethodIdentifier ? $method_id : null,
                    $self_fq_class_name,
                    $static_fq_class_name,
                    $code_location,
                    $function_storage,
                    $checked_param,
                    $param_offset,
                    $param_offset - $param_offsets[$argument_offset],
                    $function_storage?->allowsNamedArguments() ?? true,
                    $arg,
                    $arg_value_type,
                    $context,
                    $param_class_generic_params,
                    $template_result,
                    $specialize_taint,
                    $in_call_map,
                    $positional_arguments,
                    $static_is_called_class,
                    $param_offsets_known[$argument_offset],
                    $function_params,
                );

                // a template only the branches a decision dropped name falls back to its constraint, as the check of
                // the undecided param makes it
                if ($checked_param->type !== $function_param->type
                    && $function_param->type
                    && $checked_param->type
                    && $arg_value_type
                    && $template_result
                    && $template_result->template_types
                ) {
                    $kept_templates = self::getTemplateKeys($checked_param->type);

                    ArgumentAnalyzer::addConstraintFallbacks(
                        $codebase,
                        $template_result,
                        array_values(array_filter(
                            $function_param->type->getTemplateTypes(),
                            static fn(TTemplateParam $template): bool
                                => !isset($kept_templates[$template->param_name . ':' . $template->defining_class]),
                        )),
                        $function_param->type,
                        $arg_value_type,
                    );
                }
            }

            $statements_analyzer->removeSuppressedIssues($argument_suppressed_issues);
        }

        if ($template_result && $template_result->template_types) {
            self::settleInferredArguments(
                $statements_analyzer,
                $args,
                $arg_function_params,
                $context,
                $template_result,
                $self_fq_class_name,
                $static_fq_class_name,
            );
        }

        if ($function_storage && !$in_call_map && $statements_analyzer->taint_flow_graph) {
            FuncGetArgsTaints::taintArguments(
                $statements_analyzer,
                $method_id instanceof MethodIdentifier ? $method_id : $function_storage->cased_name,
                $function_storage,
                $args,
                $specialize_taint ? $code_location : null,
            );
        }

        // the type of these by-ref params names templates that later arguments bind: handled once they are bound
        foreach ($postponed_by_ref_offsets as $argument_offset => $_) {
            $handle_by_ref_arg($argument_offset);
        }

        if ($statements_analyzer->taint_flow_graph
            && $cased_method_id
            && !self::returnsInsteadOfOutputting($statements_analyzer, $cased_method_id, $args)
        ) {
            $format_removed_taints = self::getTaintsRemovedByPrintfFormat(
                $statements_analyzer,
                $cased_method_id,
                $args,
                $function_params,
            );

            foreach ($args as $argument_offset => $_) {
                if (!isset($arg_function_params[$argument_offset])) {
                    continue;
                }

                // the options, also among unpacked arguments
                if ($in_call_map
                    && isset($arg_function_params[$argument_offset][1])
                    && strtolower($cased_method_id) === 'curl_setopt_array'
                ) {
                    self::addCurlOptionArraySinks(
                        $statements_analyzer->taint_flow_graph,
                        $codebase,
                        $cased_method_id,
                        $code_location,
                    );

                    continue;
                }

                foreach ($arg_function_params[$argument_offset] as $param_offset => $function_param) {
                    $sinks = self::getArgumentSinks(
                        $statements_analyzer,
                        $cased_method_id,
                        $param_offset,
                        $args,
                        $function_params,
                        $function_param->sinks,
                    );

                    // the sinks of the values of an array parameter are on each call's own argument (see
                    // ArgumentAnalyzer::addArgumentArraySinks())
                    if ($sinks) {
                        $sink = ArgumentAnalyzer::getParameterNode(
                            $statements_analyzer,
                            $cased_method_id,
                            $method_id instanceof MethodIdentifier ? $method_id : null,
                            $function_storage,
                            $function_param,
                            $param_offset,
                            $args[$argument_offset]->value,
                            $in_call_map,
                            $specialize_taint ? $code_location : null,
                        );

                        if (!$sink) {
                            $sink = DataFlowNode::getForCallableArg(
                                $in_call_map
                                    ? 'builtin'
                                    : ($method_id instanceof MethodIdentifier
                                        ? 'magic-method'
                                        : 'callable-object'),
                                $cased_method_id,
                                $param_offset,
                                $code_location,
                                $sinks,
                            );
                        } elseif ($function_storage
                            && $specialize_taint
                            && isset($format_removed_taints[$argument_offset])
                        ) {
                            // the node is this call's own: what its format prints of this argument only
                            $sink = $sink->setTaints($sink->taints & ~$format_removed_taints[$argument_offset]);
                        }

                        $statements_analyzer->taint_flow_graph->addSink($sink);
                    }
                }
            }
        }

        $f = in_array($method_id, self::ARRAY_FILTERLIKE, true);
        if ($f || $method_id === 'array_map') {
            assert(is_string($method_id));
            if (!$has_packed_var
                // only array_filter has an optional callback
                && (count($args) < ($method_id === 'array_filter' ? 1 : 2)
                    // the array is the first parameter: it is passed by any positional argument, or by name
                    || ($f && !array_any(
                        $args,
                        static fn(PhpParser\Node\Arg $arg): bool => $arg->name === null
                            || $arg->name->name === 'array',
                    )))
            ) {
                IssueBuffer::maybeAdd(
                    new TooFewArguments(
                        'Too few arguments for ' . $method_id,
                        $code_location,
                        $method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            ArrayFunctionArgumentsAnalyzer::checkArgumentsMatch(
                $statements_analyzer,
                $context,
                $args,
                $method_id,
            );

            return;
        }

        if (($method_id === 'array_walk' || $method_id === 'array_walk_recursive')
            && isset($function_params[0], $function_params[1])
            && !$has_packed_var
            && ($array_arg = self::getArgForParam($args, $function_params, $function_params[0]->name))
            && ($array_type = $statements_analyzer->node_data->getType($array_arg->value))
            && ($callback_arg = self::getArgForParam($args, $function_params, $function_params[1]->name))
            && ($callback_type = $statements_analyzer->node_data->getType($callback_arg->value))
        ) {
            $extra_arg = isset($function_params[2])
                ? self::getArgForParam($args, $function_params, $function_params[2]->name)
                : null;

            ArrayFunctionArgumentsAnalyzer::checkArrayWalkCallback(
                $statements_analyzer,
                $context,
                $method_id,
                $array_type,
                $callback_arg,
                $callback_type,
                $extra_arg ? $statements_analyzer->node_data->getType($extra_arg->value) ?? Type::getMixed() : null,
            );
        }

        if ($method_id === 'get_class' && $args === []) {
            //get_class without args only works when inside a class
            if (!$context->self) {
                IssueBuffer::maybeAdd(
                    new TooFewArguments(
                        'Cannot call get_class() without argument outside of class scope',
                        $code_location,
                        $method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                return;
            }
        }

        self::checkArgCount(
            $statements_analyzer,
            $codebase,
            $function_storage,
            $context,
            $template_result,
            $is_variadic,
            $args,
            $function_params,
            $in_call_map,
            $method_id,
            $cased_method_id,
            $code_location,
        );

        if ($template_result && $function_storage) {
            TemplateDefaults::bindUninferredToInferredBounds($template_result, $function_storage, $codebase);

            if ($function_storage->template_defaults) {
                TemplateDefaults::bindUninferred($template_result, $function_storage, $codebase);
            }
        }
    }

    /**
     * An object whose type argument is inferred (TypeArgumentProjection::Inferred) is known, once given as a `Box<T>`,
     * by what all the arguments of the call bound `T` to: the function may give it any value of that type
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, non-empty-array<int, FunctionLikeParameter>> $arg_function_params
     */
    private static function settleInferredArguments(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $arg_function_params,
        Context $context,
        TemplateResult $template_result,
        ?string $self_fq_class_name,
        ?string $static_fq_class_name,
    ): void {
        $codebase = $statements_analyzer->codebase;

        foreach ($args as $argument_offset => $arg) {
            if ($arg->unpack || !isset($arg_function_params[$argument_offset])) {
                continue;
            }

            $param = reset($arg_function_params[$argument_offset]);
            $param_type = $param->type;

            if ($param->by_ref || $param_type === null || LeafTypes::isLeafUnion($param_type)) {
                continue;
            }

            $var_id = ExpressionIdentifier::getVarId(
                $arg->value,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
            $arg_type = $context->vars_in_scope[$var_id ?? ''] ?? null;

            if ($var_id === null
                || $arg_type === null
                || !array_any(
                    $arg_type->getAtomicTypes(),
                    static fn(Atomic $type): bool => $type instanceof TGenericObject
                        && in_array(TypeArgumentProjection::Inferred, $type->getProjections(), true),
                )
                || $param_type->getTemplateTypes() === []
            ) {
                continue;
            }

            $comparison_result = new TypeComparisonResult();

            if (UnionTypeComparator::isContainedBy(
                $codebase,
                $arg_type,
                TypeExpander::expandUnion(
                    $codebase,
                    TemplateInferredTypeReplacer::replace($param_type, $template_result, $codebase),
                    $self_fq_class_name,
                    $static_fq_class_name,
                    null,
                ),
                true,
                true,
                $comparison_result,
            ) && $comparison_result->replacement_union_type) {
                $context->vars_in_scope[$var_id] = $comparison_result->replacement_union_type;
            }
        }
    }

    /**
     * The offsets of the by-ref arguments whose type after the call names templates that a later argument or parameter
     * binds too
     *
     * @param array<int, non-empty-array<int, FunctionLikeParameter>> $arg_function_params
     * @param array<int, FunctionLikeParameter> $function_params
     * @return array<int, true>
     * @psalm-capabilities read-props
     */
    private static function getByRefOffsetsReadingLaterParams(
        TemplateResult $template_result,
        array $arg_function_params,
        array $function_params,
    ): array {
        if ($template_result->template_types === []) {
            return [];
        }

        $offsets = [];

        foreach ($arg_function_params as $argument_offset => $params) {
            $param = $params[array_key_first($params)];

            if (!$param->by_ref) {
                continue;
            }

            $template_names = self::getTemplateNames($param->out_type ?? $param->type);

            if ($template_names === []) {
                continue;
            }

            $later_template_names = [];
            $is_later = false;

            foreach ($function_params as $function_param) {
                if ($function_param->name === $param->name) {
                    $is_later = true;
                } elseif ($is_later) {
                    $later_template_names += self::getTemplateNames($function_param->type);
                }
            }

            // named arguments and those of a variadic parameter
            foreach ($arg_function_params as $other_argument_offset => $other_params) {
                if ($other_argument_offset > $argument_offset) {
                    foreach ($other_params as $other_param) {
                        $later_template_names += self::getTemplateNames($other_param->type);
                    }
                }
            }

            if (array_intersect_key($template_names, $later_template_names) !== []) {
                $offsets[$argument_offset] = true;
            }
        }

        return $offsets;
    }

    /**
     * The names of the templates $type uses anywhere, also through `key-of<T>`, `value-of<T>` and `T[K]`
     *
     * @return array<string, true>
     * @psalm-pure
     */
    private static function getTemplateNames(?Union $type): array
    {
        if ($type === null) {
            return [];
        }

        $collector = new TemplateTypeCollector(true);
        $collector->traverseArray($type->getAtomicTypes());

        $names = [];

        foreach ($collector->getTemplateTypes() as $template_type) {
            $names[$template_type->param_name] = true;
        }

        return $names;
    }

    /**
     * Whether the type holds a template of the given class or function-like (`fn-` and its id)
     *
     * @psalm-pure
     */
    private static function namesATemplateOf(Union $type, string $defining_class): bool
    {
        $collector = new TemplateTypeCollector(true);
        $collector->traverseArray($type->getAtomicTypes());

        return array_any(
            $collector->getTemplateTypes(),
            static fn(TTemplateParam $template_type): bool => $template_type->defining_class === $defining_class,
        );
    }

    /**
     * The declared type of a by-reference parameter and the type a call leaves in it, as the caller sees them: with
     * the templates replaced, and e.g. the class constants, int-masks and type aliases resolved, as for the other
     * parameters
     *
     * @return array{Union, Union}
     */
    private static function getByRefTypes(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        FunctionLikeParameter $function_param,
        PhpParser\Node\Arg $arg,
        int $param_offset,
        ?TemplateResult $template_result,
        string $method_id,
        ?FunctionLikeStorage $function_storage,
        ?string $self_fq_class_name,
        ?string $static_fq_class_name,
    ): array {
        $input_type = $statements_analyzer->node_data->getType($arg->value);

        if ($arg->unpack) {
            // the parameter takes a value of the array
            $input_type = $input_type
                ? ArrayAnalyzer::getUnpackedType($statements_analyzer->codebase, $input_type)
                : null;
            $input_type = $input_type?->isSingleAtomic()
                ? ArrayType::infer($input_type->getSingleAtomic())?->value
                : null;
        } elseif ($input_type === null && $arg->value instanceof PhpParser\Node\Expr\Variable) {
            // a variable that is not defined yet is null in the function
            $input_type = Type::getNull();
        }

        $get_type = static function (
            Union $type,
            ?Union $input_type,
        ) use (
            $statements_analyzer,
            $context,
            $param_offset,
            $template_result,
            $method_id,
            $function_storage,
            $self_fq_class_name,
            $static_fq_class_name,
        ): Union {
            $codebase = $statements_analyzer->codebase;

            if ($template_result) {
                $standin_type = TemplateStandinTypeReplacer::replace(
                    $type,
                    $template_result,
                    $codebase,
                    $statements_analyzer,
                    $input_type,
                    $param_offset,
                    $context->self,
                    $context->calling_method_id ?: $context->calling_function_id,
                    by_ref: true,
                );

                $joined_template_result = TemplateLowerBoundInference::preview(
                    $codebase,
                    $template_result,
                    $method_id,
                    true,
                    $function_storage->template_defaults ?? [],
                );

                $type = $joined_template_result->lower_bounds
                    ? TemplateInferredTypeReplacer::replace($type, $joined_template_result, $codebase)
                    : $standin_type;
            }

            return TypeExpander::expandUnion($codebase, $type, $self_fq_class_name, $static_fq_class_name, null);
        };

        $type = $function_param->type ? $get_type($function_param->type, $input_type) : Type::getMixed();

        return [$type, $function_param->out_type ? $get_type($function_param->out_type, null) : $type];
    }

    /**
     * What an array unpacked into by-reference parameters holds after the call
     *
     * @param non-empty-array<int, FunctionLikeParameter> $passed_params the parameters it may pass, by offset
     * @param array<int, Union> $out_types what the call leaves in those by reference, by offset
     * @param int|null $first_offset the offset of the parameter its first value passes, null when unknown
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getUnpackedTypeAfterCall(
        Codebase $codebase,
        Union $unpacked_type,
        array $passed_params,
        array $out_types,
        ?int $first_offset,
    ): Union {
        $unpacked_type = ArrayAnalyzer::getUnpackedType($codebase, $unpacked_type);

        if (!$unpacked_type->isSingleAtomic()) {
            return $unpacked_type;
        }

        $array_type = $unpacked_type->getSingleAtomic();

        // a value that may pass any of the parameters holds what it did, or what the call left in one of them
        $any_out_type = null;

        foreach ($out_types as $out_type) {
            $any_out_type = Type::combineUnionTypes($any_out_type, $out_type, $codebase);
        }

        if ($array_type instanceof TKeyedArray) {
            $properties = [];
            $param_offsets_by_name = [];
            $variadic_offset = null;

            foreach ($passed_params as $offset => $passed_param) {
                if ($passed_param->is_variadic) {
                    $variadic_offset = $offset;
                } else {
                    $param_offsets_by_name[$passed_param->name] = $offset;
                }
            }

            foreach ($array_type->properties as $key => $property) {
                $param_offset = null;

                if (is_string($key)) {
                    $param_offset = $param_offsets_by_name[$key] ?? $variadic_offset;
                } elseif ($array_type->is_list && $first_offset !== null) {
                    $param_offset = $first_offset + $key;

                    // the variadic parameter takes all the values left
                    if ($variadic_offset !== null && $param_offset > $variadic_offset) {
                        $param_offset = $variadic_offset;
                    }
                }

                $properties[$key] = $param_offset === null
                    ? Type::combineUnionTypes($property, $any_out_type, $codebase)
                    : ($out_types[$param_offset] ?? $property)->setPossiblyUndefined(
                        $property->possibly_undefined,
                        $property->possibly_undefined_from_try,
                    );
            }

            $array_type = TKeyedArray::make(
                $properties,
                null,
                $array_type->fallback_params === null
                    ? null
                    : [
                        $array_type->fallback_params[0],
                        Type::combineUnionTypes($array_type->fallback_params[1], $any_out_type, $codebase),
                    ],
                $array_type->is_list,
            );
        } elseif ($array_type instanceof TArray) {
            $array_type = $array_type->setTypeParams([
                $array_type->type_params[0],
                Type::combineUnionTypes($array_type->type_params[1], $any_out_type, $codebase),
            ]);
        }

        return $unpacked_type->setTypes([$array_type]);
    }

    /**
     * @param  non-empty-array<int, FunctionLikeParameter> $passed_params the parameters $arg passes, by offset
     * @param  bool $param_offset_known whether the first of them is certainly the one $arg starts at
     * @param  array<int, FunctionLikeParameter> $function_params
     * @param  array<int, PhpParser\Node\Arg> $args
     * @return false|null
     */
    private static function handlePossiblyMatchingByRefParam(
        StatementsAnalyzer $statements_analyzer,
        string $method_id,
        ?string $cased_method_id,
        array $passed_params,
        bool $param_offset_known,
        array $function_params,
        PhpParser\Node\Arg $arg,
        Context $context,
        ?TemplateResult $template_result,
        ?MethodIdentifier $method_identifier,
        ?string $self_fq_class_name,
        ?FunctionLikeStorage $function_storage,
        CodeLocation $call_location,
        bool $specialize_taint,
        array $args,
    ): ?bool {
        $codebase = $statements_analyzer->codebase;
        $argument_offset = array_key_first($passed_params);
        $function_param = $passed_params[$argument_offset];

        if (self::phpTakesArgumentByReference($method_id, $arg, $argument_offset)
            && ($arg->value instanceof VirtualPipeValue
                || $arg->value instanceof PhpParser\Node\Scalar
                || $arg->value instanceof PhpParser\Node\Expr\Cast
                || $arg->value instanceof PhpParser\Node\Expr\Array_
                || $arg->value instanceof PhpParser\Node\Expr\ClassConstFetch
                || $arg->value instanceof PhpParser\Node\Expr\BinaryOp
                || $arg->value instanceof PhpParser\Node\Expr\Ternary
                // an internal function may take other expressions by reference only when it prefers it, like
                // `stream_select()`, so only functions with storage outside the call map are strict about them
                || ($function_storage !== null
                    && !(
                        $arg->value instanceof PhpParser\Node\Expr\Variable
                        || $arg->value instanceof PhpParser\Node\Expr\ArrayDimFetch
                        || $arg->value instanceof PhpParser\Node\Expr\PropertyFetch
                        || $arg->value instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                        || $arg->value instanceof PhpParser\Node\Expr\StaticPropertyFetch
                        || $arg->value instanceof PhpParser\Node\Expr\AssignRef
                        // these are checked below, by the type of their result
                        || $arg->value instanceof PhpParser\Node\Expr\ConstFetch
                        || $arg->value instanceof PhpParser\Node\Expr\FuncCall
                        || $arg->value instanceof PhpParser\Node\Expr\MethodCall
                        || $arg->value instanceof PhpParser\Node\Expr\NullsafeMethodCall
                        || $arg->value instanceof PhpParser\Node\Expr\StaticCall
                    ))
                || (
                    (
                    $arg->value instanceof PhpParser\Node\Expr\ConstFetch
                        || $arg->value instanceof PhpParser\Node\Expr\FuncCall
                        || $arg->value instanceof PhpParser\Node\Expr\MethodCall
                        || $arg->value instanceof PhpParser\Node\Expr\StaticCall
                    ) && (
                        !($arg_value_type = $statements_analyzer->node_data->getType($arg->value))
                        || !$arg_value_type->by_ref
                    )
                ))
        ) {
            // the elements of a value that isn't a variable are passed by reference, and lost after the call
            if ($arg->unpack) {
                return null;
            }

            IssueBuffer::maybeAdd(
                new InvalidPassByReference(
                    'Parameter ' . ($argument_offset + 1) . ' of ' . $cased_method_id
                        . ($arg->value instanceof VirtualPipeValue
                            ? ' is passed by reference, but the pipe operator passes its left-hand side by value'
                            : ' expects a variable'),
                    new CodeLocation($statements_analyzer, $arg->value),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return false;
        }

        if (((self::SPECIAL_BY_REF_FUNCTIONS[$method_id] ?? 0) & self::BY_REF_OWN_OUT_TYPE) === 0) {
            $source_param = str_contains($method_id, '::') ? null : $function_param->name;
            $check_null_ref = !$function_param->type?->isNullable();

            [$by_ref_type, $by_ref_out_type] = self::getByRefTypes(
                $statements_analyzer,
                $context,
                $function_param,
                $arg,
                $argument_offset,
                $template_result,
                $method_id,
                $function_storage,
                $self_fq_class_name,
                $method_identifier?->fq_class_name,
            );

            if ($arg->unpack) {
                if ($function_param->is_variadic) {
                    $by_ref_type = new Union([new TArray([Type::getInt(), $by_ref_type])]);
                    $by_ref_out_type = new Union([new TArray([Type::getInt(), $by_ref_out_type])]);
                } else {
                    $out_types = [];

                    foreach ($passed_params as $param_offset => $passed_param) {
                        if ($passed_param->by_ref) {
                            [, $out_types[$param_offset]] = self::getByRefTypes(
                                $statements_analyzer,
                                $context,
                                $passed_param,
                                $arg,
                                $param_offset,
                                $template_result,
                                $method_id,
                                $function_storage,
                                $self_fq_class_name,
                                $method_identifier?->fq_class_name,
                            );
                        }
                    }

                    $by_ref_type = self::getUnpackedTypeAfterCall(
                        $codebase,
                        $statements_analyzer->node_data->getType($arg->value) ?? Type::getMixed(),
                        $passed_params,
                        $out_types,
                        $param_offset_known ? $argument_offset : null,
                    );
                    $by_ref_out_type = $by_ref_type;
                }
            }

            $out_type_given_args = $argument_offset === 0
                ? self::getOutTypeGivenSecondArg(
                    $statements_analyzer,
                    $context,
                    strtolower($method_id),
                    $arg,
                    $args,
                    $function_params,
                )
                : null;
            $by_ref_out_type = $out_type_given_args ?? $by_ref_out_type;

            // what the function-like leaves in the parameter (see FunctionLikeAnalyzer::taintByRefParamsOut())
            $out_type_holds_value = $out_type_given_args !== null && strtolower($method_id) === 'settype';
            if ($function_storage !== null
                && ($graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
            ) {
                $out_nodes = self::getByRefParamOutNodes(
                    $statements_analyzer,
                    $arg->value,
                    $cased_method_id ?? $method_id,
                    $method_identifier,
                    $function_storage,
                    $function_param,
                    $argument_offset,
                    $specialize_taint ? $call_location : null,
                );

                foreach ($out_nodes as $out_node) {
                    $graph->addNode($out_node);
                }

                // the value passed may still be there after a call of a function-like whose body isn't
                // analyzed: one without a body, or out of the project files
                $out_type_holds_value = self::hasAnalyzedBody($codebase, $method_identifier, $function_storage);

                $by_ref_out_type = $out_type_holds_value
                    ? $by_ref_out_type->setParentNodes($out_nodes)
                    : $by_ref_out_type->addParentNodes($out_nodes);
            }

            // a builtin filling this parameter with data given to other ones (preg_match(), ...)
            if ($function_storage === null
                && ($graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
            ) {
                $by_ref_out_type = self::addByRefFlows(
                    $statements_analyzer,
                    $graph,
                    $arg,
                    $args,
                    $method_id,
                    $function_param,
                    $function_params,
                    $call_location,
                    $by_ref_out_type,
                );
            }

            // a variable a column of the rows of a statement is bound to (mysqli_stmt::bind_result())
            if (($graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
                && ($bound_node = DatabaseTaints::getBoundResultNode(
                    $statements_analyzer,
                    $method_identifier !== null
                        ? (string) ($codebase->methods->getDeclaringMethodId($method_identifier) ?? $method_identifier)
                        : $method_id,
                    $arg,
                    $argument_offset,
                )) !== null
            ) {
                $graph->addNode($bound_node);
                $by_ref_out_type = $by_ref_out_type->addParentNodes([$bound_node->id => $bound_node]);
            }

            // a builtin reading from outside the program into this parameter (socket_recv(), ...)
            if ($source_param !== null
                && ($graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
                && ($source_taints = InternalTaintSourceMap::getTaints(
                    $method_id,
                    $source_param,
                    $statements_analyzer->codebase->getInputTaints(),
                )) !== 0
            ) {
                $by_ref_out_type = InternalTaintSourceMap::addSource(
                    $graph,
                    $statements_analyzer,
                    $arg->value,
                    $method_id . '($' . $source_param . ')',
                    $source_taints,
                    $context,
                    $by_ref_out_type,
                );
            }

            AssignmentAnalyzer::assignByRefParam(
                $statements_analyzer,
                $arg->value,
                $by_ref_type,
                $by_ref_out_type,
                $context,
                $method_id && (str_contains($method_id, '::') || !InternalCallMapHandler::inCallMap($method_id)),
                $check_null_ref,
                $out_type_holds_value,
                $function_param->may_keep_reference,
                // a call only throws on null when the native type refuses it
                $function_param->signature_type !== null
                    && !$function_param->signature_type->isNullable()
                    && !$function_param->signature_type->isMixed(),
                $argument_offset,
                $cased_method_id,
            );
        }

        return null;
    }

    /**
     * The type a call of array_walk(), array_walk_recursive() or settype() leaves in its first argument $arg, when it
     * is known from the second one, or null
     *
     * @param lowercase-string $function_id
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     */
    private static function getOutTypeGivenSecondArg(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $function_id,
        PhpParser\Node\Arg $arg,
        array $args,
        array $function_params,
    ): ?Union {
        if (!in_array($function_id, ['array_walk', 'array_walk_recursive', 'settype'], true)
            || !isset($function_params[1])
            || !($second_arg = self::getArgForParam($args, $function_params, $function_params[1]->name))
            || !($second_type = $statements_analyzer->node_data->getType($second_arg->value))
        ) {
            return null;
        }

        $type = $statements_analyzer->node_data->getType($arg->value);

        if ($function_id !== 'settype') {
            return $type
                ? ArrayFunctionArgumentsAnalyzer::getArrayWalkOutType(
                    $statements_analyzer,
                    $context,
                    $type,
                    $second_type,
                    $function_id === 'array_walk_recursive',
                )
                : null;
        }

        if (!$second_type->isSingleStringLiteral()) {
            return null;
        }

        // the second argument may have assigned the variable
        $type_in_scope = $arg->value instanceof PhpParser\Node\Expr\Variable && is_string($arg->value->name)
            ? $context->vars_in_scope['$' . $arg->value->name] ?? null
            : null;

        if ($type_in_scope !== null && !$type_in_scope->possibly_undefined) {
            $type = $type_in_scope;
        }

        return CastAnalyzer::getSettypeOutType(
            $statements_analyzer,
            $context,
            $type ?? Type::getMixed(),
            $arg->value,
            $second_type->getSingleStringLiteral()->value,
        );
    }

    /**
     * The names of the parameters of a builtin whose taints flow into its by-reference parameter $function_param, each
     * with the type of the path it flows through, or null for a plain flow (see
     * dictionaries/InternalTaintByRefFlowMap.php, which names the parameters as the newest PHP version does)
     *
     * @param array<int, FunctionLikeParameter> $function_params
     * @return array<string, ?string>
     * @psalm-capabilities read-props|read-globals|write-globals|io
     */
    private static function getByRefFlowInputs(
        string $function_id,
        FunctionLikeParameter $function_param,
        array $function_params,
    ): array {
        if (self::$by_ref_flow_map === null) {
            /** @var array<lowercase-string, array<string, array<int|string, string>>> */
            self::$by_ref_flow_map = require(dirname(__DIR__, 7) . '/dictionaries/InternalTaintByRefFlowMap.php');
        }

        $flows = self::$by_ref_flow_map[strtolower($function_id)] ?? [];
        $inputs = $flows[$function_param->name] ?? null;
        if ($inputs === null) {
            $offset = array_search($function_param, $function_params, true);
            $newest_name = $offset === false
                ? null
                : InternalCallMapHandler::getNewestParamNames($function_id)[$offset] ?? null;
            $inputs = $newest_name === null ? [] : $flows[$newest_name] ?? [];
        }

        $analysed_inputs = [];
        foreach ($inputs as $input_key => $input_value) {
            [$input_name, $path_type] = is_int($input_key) ? [$input_value, 'arg'] : [$input_key, $input_value];
            $path_type = DecodingCalls::getDeclaredPathType($function_id, $path_type);
            // `callback(&)`: what the callables given to the parameter leave in their by-reference parameters
            $suffix = str_ends_with($input_name, '(&)') ? '(&)' : '';
            $input_name = InternalCallMapHandler::getAnalysedParamName(
                $function_id,
                $suffix === '' ? $input_name : substr($input_name, 0, -3),
                $function_params,
            );
            if ($input_name !== null) {
                $analysed_inputs[$input_name . $suffix] = $path_type === 'arg' ? null : $path_type;
            }
        }

        return $analysed_inputs;
    }

    /**
     * The arguments of a call to a function of the call map by the offset of their parameter, so that code reading
     * them by position also finds named arguments given in another order
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<int, PhpParser\Node\Arg>
     */
    public static function getCallMapArgs(string $function_id, array $args): array
    {
        if (!array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->name !== null)) {
            return $args;
        }

        $callables = InternalCallMapHandler::getCallablesFromCallMap($function_id);

        return $callables !== null && $callables[0]->params !== null
            ? self::getArgsByParam($args, $callables[0]->params)
            : $args;
    }

    /**
     * The arguments by the offset of the parameter each one is given to, by position or by name. A variadic parameter
     * gets its first argument only.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @return array<int, PhpParser\Node\Arg>
     * @psalm-mutation-free
     */
    public static function getArgsByParam(array $args, array $function_params): array
    {
        $args_by_param = [];

        foreach ($function_params as $offset => $param) {
            $arg = self::getArgForParam($args, $function_params, $param->name);

            if ($arg !== null) {
                $args_by_param[$offset] = $arg;
            }
        }

        return $args_by_param;
    }

    /**
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @psalm-mutation-free
     */
    public static function getArgForParam(array $args, array $function_params, string $param_name): ?PhpParser\Node\Arg
    {
        foreach ($args as $arg) {
            if ($arg->name !== null && $arg->name->name === $param_name) {
                return $arg;
            }
        }

        foreach ($function_params as $offset => $param) {
            if ($param->name === $param_name) {
                return isset($args[$offset]) && $args[$offset]->name === null ? $args[$offset] : null;
            }
        }

        return null;
    }

    /**
     * The argument passed for the parameter at $position called $name: by its name, or by its position if it isn't
     * named. Null if it isn't passed or, with $stop_at_unpack, an argument before it is unpacked; without it, an
     * unpacked argument at $position is returned
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-mutation-free
     */
    public static function getArgByPositionOrName(
        array $args,
        int $position,
        string $name,
        bool $stop_at_unpack = true,
    ): ?PhpParser\Node\Arg {
        foreach ($args as $i => $arg) {
            if ($arg->unpack && $stop_at_unpack) {
                return null;
            }

            if ($arg->name !== null ? $arg->name->name === $name : $i === $position) {
                return $arg;
            }
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function hasAnalyzedBody(
        Codebase $codebase,
        ?MethodIdentifier $method_id,
        FunctionLikeStorage $storage,
    ): bool {
        $declaring_method_id = $method_id !== null ? $codebase->methods->getDeclaringMethodId($method_id) : null;

        if ($declaring_method_id !== null) {
            $storage = $codebase->methods->getStorage($declaring_method_id);

            // the arguments of a call through an alias of a trait method don't flow into its body
            if ($storage->abstract || strtolower((string) $storage->cased_name) !== $method_id?->method_name) {
                return false;
            }
        } elseif ($storage instanceof MethodStorage) {
            // a magic method has no body: `__call()` and `__callStatic()` take its arguments by value
            return false;
        }

        return $storage->location !== null
            && $codebase->config->isInProjectDirs($storage->location->file_path);
    }

    /**
     * The type $by_ref_out_type a call of the builtin $method_id leaves in the argument $arg of its by-reference
     * parameter $function_param, with what flows there from its other arguments (see
     * dictionaries/InternalTaintByRefFlowMap.php)
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     */
    private static function addByRefFlows(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        PhpParser\Node\Arg $arg,
        array $args,
        string $method_id,
        FunctionLikeParameter $function_param,
        array $function_params,
        CodeLocation $call_location,
        Union $by_ref_out_type,
    ): Union {
        $by_ref_flow_inputs = self::getByRefFlowInputs($method_id, $function_param, $function_params);
        $pattern_arg = $method_id === 'preg_match' || $method_id === 'preg_match_all'
            ? self::getArgByPositionOrName($args, 0, 'pattern')
            : null;
        $pattern_type = $pattern_arg ? $statements_analyzer->node_data->getType($pattern_arg->value) : null;
        $removed_taints = $pattern_type?->isSingleStringLiteral() === true && !$pattern_type->isFromTypeVariable()
            ? PatternCharacters::getTaintsNotInMatches($pattern_type->getSingleStringLiteral()->value)
            : 0;

        foreach ($by_ref_flow_inputs as $input_name => $path_type) {
            // what the callables given to the parameter leave in their by-reference parameters
            $from_callable_refs = str_ends_with($input_name, '(&)');
            $input_arg = self::getArgForParam(
                $args,
                $function_params,
                $from_callable_refs ? substr($input_name, 0, -3) : $input_name,
            );
            $input_type = $input_arg ? $statements_analyzer->node_data->getType($input_arg->value) : null;

            if ($from_callable_refs && $input_type) {
                $by_ref_out_type = $by_ref_out_type->addParentNodes(
                    self::getNodesChangedByCallables(
                        $statements_analyzer,
                        $graph,
                        $arg->value,
                        $method_id . '(&$' . $function_param->name . ')',
                        $call_location,
                    ),
                );
                $input_type = Type::getMixed()->setParentNodes(
                    FunctionCallReturnTypeFetcher::getCallableByRefOutNodes($statements_analyzer, $input_type),
                );
            }

            if (!$input_type || !$input_type->parent_nodes) {
                continue;
            }

            if ($path_type === null && $from_callable_refs) {
                $by_ref_out_type = $by_ref_out_type->addParentNodes($input_type->parent_nodes);

                continue;
            }

            $flow_node = DataFlowNode::getForAssignment(
                $method_id . '($' . $function_param->name . ')',
                $call_location,
            );
            $graph->addNode($flow_node);

            // the parts of a string (preg_match(), sscanf(), ...): a value after a URL start can be one alone
            foreach ($input_type->parent_nodes as $parent_node) {
                $graph->addPath(
                    $parent_node,
                    $flow_node,
                    $path_type ?? '=',
                    0,
                    $removed_taints,
                    0,
                    $from_callable_refs ? 0 : TaintShadows::ALL,
                );
            }

            $by_ref_out_type = $by_ref_out_type->addParentNodes([$flow_node->id => $flow_node]);
        }

        return $by_ref_out_type;
    }

    /**
     * What an argument a builtin passes the elements of to callables by reference (array_walk()) still holds after the
     * call. The callables can cut it: a value after a URL start can be left alone (see TaintShadows).
     *
     * @return array<string, DataFlowNode>
     */
    private static function getNodesChangedByCallables(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        PhpParser\Node\Expr $expr,
        string $label,
        CodeLocation $call_location,
    ): array {
        $parent_nodes = $statements_analyzer->node_data->getType($expr)->parent_nodes ?? [];

        if ($parent_nodes === []) {
            return [];
        }

        $changed_node = DataFlowNode::getForAssignment($label, $call_location);
        $graph->addNode($changed_node);

        foreach ($parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $changed_node, '=', 0, 0, 0, TaintShadows::ALL);
        }

        return [$changed_node->id => $changed_node];
    }

    /**
     * The nodes of what the function-like called leaves in a by-reference parameter: that of the
     * method in the class it appears in, specialized to the call like its arguments and return, or
     * that of its body analyzed for the class of the object (see InheritedMethodTaints). The overrides
     * the call may run instead leave theirs to the former (see
     * FunctionLikeAnalyzer::taintOverriddenByRefParamsOut()).
     *
     * @return non-empty-array<string, DataFlowNode>
     */
    private static function getByRefParamOutNodes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        string $cased_function_id,
        ?MethodIdentifier $method_id,
        FunctionLikeStorage $storage,
        FunctionLikeParameter $param,
        int $argument_offset,
        ?CodeLocation $specialization_location,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $declaring_method_id = $method_id !== null ? $codebase->methods->getDeclaringMethodId($method_id) : null;
        $is_final = false;

        // a magic method has none
        if ($method_id !== null && $declaring_method_id !== null) {
            $cased_function_id = FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $method_id);
            $storage = $codebase->methods->getStorage($declaring_method_id);
            $is_final = $storage->final;
        }

        $get_out_node = static fn(): DataFlowNode => DataFlowNode::getForMethodArgumentOut(
            $cased_function_id,
            // the arguments a variadic parameter takes share its node
            $storage->getParamOffset($param->name) ?? $argument_offset,
            $storage,
            $specialization_location,
        );
        $out_node = $get_out_node();

        if ($method_id === null || $declaring_method_id === null) {
            return [$out_node->id => $out_node];
        }

        // like the argument (see ArgumentAnalyzer::processTaintedness())
        /** @var string|null $body_class set by StaticCallAnalyzer */
        $body_class = $expr->getAttribute(InheritedMethodTaints::BODY_CLASS_ATTRIBUTE);
        $body_suffix = $body_class === null
            ? null
            : InheritedMethodTaints::getBodySuffix($statements_analyzer, $body_class, $declaring_method_id);
        $body_suffix ??= InheritedMethodTaints::getBodySuffix(
            $statements_analyzer,
            $method_id->fq_class_name,
            $declaring_method_id,
        );

        if ($body_suffix === null) {
            return [$out_node->id => $out_node];
        }

        $body_out_node = InheritedMethodTaints::withMethodSuffix($declaring_method_id, $body_suffix, $get_out_node);

        if ($is_final
            || $expr->getAttribute(ArgumentAnalyzer::NON_VIRTUAL_CALL_ATTRIBUTE) === true
            || $codebase->classlike_storage_provider->get($method_id->fq_class_name)->final
        ) {
            return [$body_out_node->id => $body_out_node];
        }

        return [$body_out_node->id => $body_out_node, $out_node->id => $out_node];
    }

    /**
     * @return false|null
     */
    private static function evaluateArbitraryParam(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $arg,
        Context $context,
    ): ?bool {
        // the function or method being called is unknown: a variable or a static property may be passed by reference
        // and is handled below, any other expression is evaluated
        if (!$arg->value instanceof PhpParser\Node\Expr\Variable
            && !$arg->value instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            $was_inside_call = $context->inside_call;
            $context->inside_call = true;

            if (ExpressionAnalyzer::analyze($statements_analyzer, $arg->value, $context) === false) {
                $context->inside_call = $was_inside_call;

                return false;
            }

            $context->inside_call = $was_inside_call;
        }

        // a reference to a property doesn't change what the property can hold
        $var_id = $arg->value instanceof PhpParser\Node\Expr\PropertyFetch
            || $arg->value instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            ? null
            : ExpressionIdentifier::getVarId(
                $arg->value,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

        if ($var_id) {
            if ($arg->value instanceof PhpParser\Node\Expr\Variable) {
                $statements_analyzer->registerPossiblyUndefinedVariable($var_id, $arg->value);
            }

            // a reference can't create a static property, so one that isn't known yet is fetched, and checked, as
            // is a superglobal, which is set
            if ($context->hasVariable($var_id)
                ? $context->vars_in_scope[$var_id]->isNull()
                : !$arg->value instanceof PhpParser\Node\Expr\StaticPropertyFetch
                    && !($arg->value instanceof PhpParser\Node\Expr\Variable
                        && VariableFetchAnalyzer::isReadAsSetSuperGlobal($var_id))
            ) {
                if (!isset($context->vars_in_scope[$var_id])
                    && $arg->value instanceof PhpParser\Node\Expr\Variable
                ) {
                    IssueBuffer::maybeAdd(
                        new PossiblyUndefinedVariable(
                            'Variable ' . $var_id
                                . ' must be defined prior to use within an unknown function or method',
                            new CodeLocation($statements_analyzer, $arg->value),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                // we don't know if it exists, assume it's passed by reference
                $context->vars_in_scope[$var_id] = Type::getMixed();
                $context->vars_possibly_in_scope[$var_id] = true;
            } else {
                $was_inside_call = $context->inside_call;
                $context->inside_call = true;
                ExpressionAnalyzer::analyze($statements_analyzer, $arg->value, $context);
                $context->inside_call = $was_inside_call;

                // an undefined static property has no type to keep
                if (isset($context->vars_in_scope[$var_id])) {
                    $context->removeVarFromConflictingClauses(
                        $var_id,
                        $context->vars_in_scope[$var_id],
                        $statements_analyzer,
                    );

                    $t = $context->vars_in_scope[$var_id]->getBuilder();
                    foreach ($t->getAtomicTypes() as $type) {
                        if ($type instanceof TArray && $type->isEmptyArray()) {
                            $t->removeType('array');
                            $t->addType(
                                new TArray(
                                    [Type::getArrayKey(), Type::getMixed()],
                                ),
                            );
                        }
                    }
                    $context->vars_in_scope[$var_id] = $t->freeze();
                }
            }
        }

        return null;
    }

    /**
     * A property taken by reference is written through the reference
     */
    public static function handleByRefPropertyFetch(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\PropertyFetch $fetch,
    ): void {
        $prop_name = InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $fetch);

        if ($prop_name === null) {
            return;
        }

        // @todo atm only works for simple fetch, $a->foo, not $a->foo->bar
        // I guess there's a function to do this, but I couldn't locate it
        $var_id = ExpressionIdentifier::getVarId(
            $fetch->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($fetch->var instanceof PhpParser\Node\Expr\Variable
            && $fetch->var->name === 'this'
            && !empty($statements_analyzer->getFQCLN())
        ) {
            self::handleByRefReadonlyArg(
                $statements_analyzer,
                $context,
                $fetch,
                $statements_analyzer->getFQCLN(),
                $prop_name,
                $var_id,
            );

            return;
        }

        $receiver_type = $statements_analyzer->node_data->getType($fetch->var)
            ?? ($var_id !== null ? $context->vars_in_scope[$var_id] ?? null : null);

        if ($receiver_type === null) {
            return;
        }

        foreach ($receiver_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNamedObject) {
                self::handleByRefReadonlyArg(
                    $statements_analyzer,
                    $context,
                    $fetch,
                    $atomic_type->value,
                    $prop_name,
                    $var_id,
                );
            }
        }
    }

    private static function handleByRefReadonlyArg(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        string $fq_class_name,
        string $prop_name,
        ?string $lhs_var_id,
    ): void {
        $property_id = $fq_class_name . '::$' . $prop_name;

        $declaring_class_storage = self::getDeclaringClassStorage($statements_analyzer, $property_id, $prop_name);

        if ($declaring_class_storage !== null) {
            InstancePropertyAssignmentAnalyzer::trackPropertyImpurity(
                $statements_analyzer,
                $stmt,
                $property_id,
                $declaring_class_storage->properties[$prop_name],
                $declaring_class_storage,
                $context,
                $lhs_var_id,
                true,
            );
        }
    }

    /**
     * The storage of the class declaring the property, null when it is unknown
     */
    public static function getDeclaringClassStorage(
        StatementsAnalyzer $statements_analyzer,
        string $property_id,
        string $prop_name,
    ): ?ClassLikeStorage {
        $codebase = $statements_analyzer->codebase;
        $declaring_property_class = (string) $codebase->properties->getDeclaringClassForProperty(
            $property_id,
            true,
            $statements_analyzer,
        );

        try {
            $declaring_class_storage = $codebase->classlike_storage_provider->get($declaring_property_class);
        } catch (InvalidArgumentException) {
            return null;
        }

        return isset($declaring_class_storage->properties[$prop_name]) ? $declaring_class_storage : null;
    }

    /**
     * @return false|null
     */
    private static function handleByRefFunctionArg(
        StatementsAnalyzer $statements_analyzer,
        ?string $method_id,
        int $argument_offset,
        PhpParser\Node\Arg $arg,
        Context $context,
    ): ?bool {
        $var_id = ExpressionIdentifier::getVarId(
            $arg->value,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($arg->value instanceof PhpParser\Node\Expr\PropertyFetch) {
            self::handleByRefPropertyFetch($statements_analyzer, $context, $arg->value);

            if ($arg->value->name instanceof PhpParser\Node\Identifier) {
                $var_id = ExpressionIdentifier::getVarId(
                    $arg->value->var,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                );
            }
        }

        $was_inside_by_ref_offset = $context->inside_by_ref_offset;
        $context->inside_by_ref_offset = $arg->value instanceof PhpParser\Node\Expr\ArrayDimFetch
            && self::phpTakesArgumentByReference($method_id, $arg, $argument_offset);

        $read_as_set_superglobal = $var_id !== null
            && $arg->value instanceof PhpParser\Node\Expr\Variable
            && VariableFetchAnalyzer::isReadAsSetSuperGlobal($var_id);

        try {
            $is_array_function = $method_id !== null
                && ((self::SPECIAL_BY_REF_FUNCTIONS[$method_id] ?? 0) & self::BY_REF_ARRAY_FUNCTION) !== 0;

            // passing a variable by reference defines it, as null when it was not set (a superglobal is read as set)
            if ($var_id !== null
                && !$read_as_set_superglobal
                && $arg->value instanceof PhpParser\Node\Expr\Variable
                && isset($context->vars_in_scope[$var_id])
                && ($context->vars_in_scope[$var_id]->possibly_undefined
                    || $context->vars_in_scope[$var_id]->possibly_undefined_from_try)
            ) {
                $var_type = $context->vars_in_scope[$var_id]->setPossiblyUndefined(false, false);

                $context->vars_in_scope[$var_id] = $var_type->isNullable() || $var_type->hasMixed()
                    ? $var_type
                    : $var_type->getBuilder()->addType(new TNull())->freeze();
            }

            if (($var_id && (isset($context->vars_in_scope[$var_id]) || $read_as_set_superglobal))
                || $is_array_function
            ) {
                $was_inside_assignment = $context->inside_assignment;
                $context->inside_assignment = true;

                // if the variable is in scope, get or we're in a special array function,
                // figure out its type before proceeding
                if (ExpressionAnalyzer::analyze(
                    $statements_analyzer,
                    $arg->value,
                    $context,
                ) === false) {
                    $context->inside_assignment = $was_inside_assignment;

                    return false;
                }

                $context->inside_assignment = $was_inside_assignment;
            }

            // special handling for array sort
            if ($argument_offset === 0 && $is_array_function) {
                if (in_array($method_id, ['array_pop', 'array_shift'], true)) {
                    ArrayFunctionArgumentsAnalyzer::handleByRefArrayAdjustment(
                        $statements_analyzer,
                        $arg,
                        $context,
                        $method_id === 'array_shift',
                    );

                    return null;
                }

                // noops
                if (in_array($method_id, ['reset', 'end', 'next', 'prev', 'ksort'], true)) {
                    return null;
                }

                if (($arg_value_type = $statements_analyzer->node_data->getType($arg->value))
                    && $arg_value_type->hasArray()
                ) {
                    /**
                     * @var TArray|TKeyedArray
                     */
                    $array_type = $arg_value_type->getArray();

                    if ($array_type instanceof TKeyedArray) {
                        $array_type = $array_type->getGenericArrayType();
                    }

                    $by_ref_type = new Union([$array_type]);

                    AssignmentAnalyzer::assignByRefParam(
                        $statements_analyzer,
                        $arg->value,
                        $by_ref_type,
                        $by_ref_type,
                        $context,
                        false,
                    );

                    return null;
                }
            }

            if (!$arg->value instanceof PhpParser\Node\Expr\Variable
                && ExpressionAnalyzer::analyze($statements_analyzer, $arg->value, $context) === false
            ) {
                return false;
            }

            return null;
        } finally {
            $context->inside_by_ref_offset = $was_inside_by_ref_offset;
        }
    }

    /**
     * Whether PHP takes the argument by reference, creating the array offset passed as it: a stub may take by
     * reference what PHP doesn't, as the one of fclose() does to close the resource it is given
     */
    private static function phpTakesArgumentByReference(
        ?string $method_id,
        PhpParser\Node\Arg $arg,
        int $argument_offset,
    ): bool {
        $callables = $method_id === null ? null : InternalCallMapHandler::getCallablesFromCallMap($method_id);

        if ($callables === null) {
            return true;
        }

        foreach ($callables as $callable) {
            if (self::getParamOfArg($callable->params ?? [], $arg, $argument_offset)?->by_ref) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param   list<PhpParser\Node\Arg> $args
     * @param   array<int,FunctionLikeParameter>        $function_params
     * @param   array<string, array<string, Union>>  $class_generic_params
     */
    private static function getProvisionalTemplateResultForFunctionLike(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        ?ClassLikeStorage $class_storage,
        ?string $self_fq_class_name,
        ?ClassLikeStorage $calling_class_storage,
        FunctionLikeStorage $function_storage,
        array $class_generic_params,
        TemplateResult $template_result,
        array $args,
        array $function_params,
    ): ?TemplateResult {
        $template_types = CallAnalyzer::getTemplateTypesForCall(
            $codebase,
            $class_storage,
            $self_fq_class_name,
            $calling_class_storage,
            $function_storage->template_types ?: [],
            $class_generic_params,
        );

        if ($template_types === []) {
            // the parameters are still written to through a `*`, and `static` has the type arguments of the receiver
            return $template_result->star_bindings !== []
                || $template_result->static_class_type instanceof TGenericObject
                || $template_result->trait_user_static_type instanceof TGenericObject
                ? $template_result
                : null;
        }

        if (!$template_result->template_types) {
            $template_result->template_types = $template_types;
        }

        // a template the receiver binds to a type is checked through each argument against that type: what the
        // parameter of a closure argument takes does not bound it again
        $upper_bounds_before = $template_result->upper_bounds;

        foreach ($args as $argument_offset => $arg) {
            $function_param = self::getParamOfArg($function_params, $arg, $argument_offset);

            // a type that names no template binds none
            if (!$function_param
                || !$function_param->type
                || LeafTypes::isLeafUnion($function_param->type)
            ) {
                continue;
            }

            $arg_value_type = $statements_analyzer->node_data->getType($arg->value);

            if (!$arg_value_type) {
                continue;
            }

            // a closure is checked against the param with its conditionals decided, as it is typed
            $fleshed_out_param_type = TypeExpander::expandUnion(
                $codebase,
                ($arg->unpack
                    ? $function_param
                    : self::withConditionalsInCallableParamsDecided(
                        $statements_analyzer,
                        $context,
                        $args,
                        $function_params,
                        $argument_offset,
                        $function_param,
                        $template_result,
                    ))->type ?? $function_param->type,
                $class_storage->name ?? null,
                $calling_class_storage->name ?? null,
                null,
                true,
                false,
                $calling_class_storage->final ?? false,
            );

            TemplateStandinTypeReplacer::fillTemplateResult(
                $fleshed_out_param_type,
                $template_result,
                $codebase,
                $statements_analyzer,
                $arg_value_type,
                $argument_offset,
                $context->self,
                $context->calling_method_id ?: $context->calling_function_id,
                false,
            );
        }

        // the usual case: no argument bounds a template from above
        if ($template_result->upper_bounds === $upper_bounds_before) {
            return $template_result;
        }

        foreach ($class_generic_params as $template_name => $type_map) {
            foreach ($type_map as $defining_id => $bound_type) {
                // a type variable is still taking the bounds of what the object is used with, and a mixed param of a
                // callable is not compared with what the argument takes
                if ($bound_type->hasMixed()) {
                    continue;
                }

                if ((new ContainsTypeVariableVisitor())->isIn($bound_type)) {
                    continue;
                }

                if (isset($upper_bounds_before[$template_name][$defining_id])) {
                    $template_result->upper_bounds[$template_name][$defining_id]
                        = $upper_bounds_before[$template_name][$defining_id];
                } else {
                    unset($template_result->upper_bounds[$template_name][$defining_id]);
                }
            }
        }

        return $template_result;
    }

    /**
     * How many parameters an unpacked value passes at least
     *
     * @return 0|positive-int
     * @psalm-pure
     */
    private static function getLeastUnpackedArgs(Atomic $unpacked_type): int
    {
        if ($unpacked_type instanceof TKeyedArray && $unpacked_type->is_list) {
            return count(array_filter(
                $unpacked_type->properties,
                static fn(Union $property_type): bool => !$property_type->possibly_undefined,
            ));
        }

        return $unpacked_type instanceof TNonEmptyArray && $unpacked_type->type_params[0]->isInt() ? 1 : 0;
    }

    /**
     * How many parameters an unpacked array passes, null when it isn't known
     *
     * @return 0|positive-int|null
     * @psalm-pure
     */
    private static function getUnpackedCount(Atomic $unpacked_type): ?int
    {
        if ($unpacked_type instanceof TKeyedArray) {
            return $unpacked_type->fallback_params === null && $unpacked_type->allShapeKeysAlwaysDefined()
                ? count($unpacked_type->properties)
                : null;
        }

        if ($unpacked_type instanceof TNonEmptyArray) {
            return $unpacked_type->count;
        }

        return $unpacked_type instanceof TArray && $unpacked_type->type_params[1]->isNever() ? 0 : null;
    }

    /**
     * How many arguments a call passes at least: an unpacked array can give none at all
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    public static function getLeastArgCount(array $args, NodeDataProvider $node_data): int
    {
        $least_args = 0;

        foreach ($args as $arg) {
            $unpacked_type = $arg->unpack ? $node_data->getType($arg->value) : null;

            $least_args += !$arg->unpack
                ? 1
                : ($unpacked_type !== null
                    ? min(array_map(self::getLeastUnpackedArgs(...), $unpacked_type->getAtomicTypes()))
                    : 0);
        }

        return $least_args;
    }

    /**
     * @param   array<int, PhpParser\Node\Arg>  $args
     * @param   array<int,FunctionLikeParameter>        $function_params
     */
    private static function checkArgCount(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        ?FunctionLikeStorage $function_storage,
        Context $context,
        ?TemplateResult $template_result,
        bool $is_variadic,
        array $args,
        array $function_params,
        bool $in_call_map,
        string|MethodIdentifier|null $method_id,
        ?string $cased_method_id,
        CodeLocation $code_location,
    ): void {
        $callee = $cased_method_id ?: (string) $method_id;

        if ($callee === '') {
            // a callable value has no name: describe it by its parameter types
            $callee = 'callable(' . implode(', ', array_map(
                static fn(FunctionLikeParameter $param): string => $param->type
                    ? $param->type->getId()
                    : 'mixed',
                $function_params,
            )) . ')';
        }

        $least_args = self::getLeastArgCount($args, $statements_analyzer->node_data);

        if (!$is_variadic
            && $least_args > count($function_params)
            && ($in_call_map
                || !$function_storage instanceof MethodStorage
                || $function_storage->is_static
                || ($method_id instanceof MethodIdentifier
                    && $method_id->method_name === '__construct'))
        ) {
            IssueBuffer::maybeAdd(
                new TooManyArguments(
                    'Too many arguments for ' . $callee
                    . ' - expecting ' . count($function_params) . ' but saw ' . $least_args,
                    $code_location,
                    (string)$method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        // an unpacked array can give less (or more) than one argument
        if (count($args) < count($function_params)
            || array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)
        ) {
            $all_function_params = $function_params;
            // whether the arguments of an unpacked value may pass the parameters left
            $may_be_passed = false;

            //we're gonna loop over given args and unset them from the function_params.
            // If some mandatory params are left at the end, we'll throw an error
            foreach ($args as $arg) {
                // when the argument is not named, we can remove the params in order
                if ($arg->name === null) {
                    // if we're unpacking, we try to unset the exact number of params, if we can't we give up and return
                    if ($arg->unpack) {
                        $arg_value_type = $statements_analyzer->node_data->getType($arg->value);

                        if ($arg_value_type) {
                            $arg_value_type = ArrayAnalyzer::getUnpackedType($codebase, $arg_value_type);
                        }

                        if (!$arg_value_type || !$arg_value_type->hasArray()) {
                            $may_be_passed = true;
                            continue;
                        }

                        if ($arg_value_type->isSingleAtomic()
                            && ($atomic_arg_type = $arg_value_type->getSingleAtomic()) instanceof TKeyedArray
                            && !$atomic_arg_type->is_list
                            // integer keys name no parameter: they pass as many arguments as there are keys
                            && !array_all(
                                array_keys($atomic_arg_type->properties),
                                static fn(int|string $key): bool => is_int($key),
                            )
                        ) {
                            // the rest of an unsealed shape may hold any of the other parameters
                            if ($atomic_arg_type->fallback_params !== null) {
                                $may_be_passed = true;
                            }

                            $function_params = array_values($function_params);
                            $next_position = $codebase->analysis_php_version_id >= 8_00_00 ? 0 : null;

                            // if we have a single shape, the integer keys before the string ones pass the next
                            // params, and the string keys the params they name
                            foreach ($atomic_arg_type->properties as $property_name => $property_type) {
                                $position = null;

                                if (is_string($property_name)) {
                                    $next_position = null;
                                } elseif ($next_position !== null) {
                                    $position = $next_position++;
                                }

                                foreach ($function_params as $k => $param) {
                                    if (($k === $position || $param->name === $property_name)
                                        // it has its default value when the key is missing
                                        && (!$property_type->possibly_undefined || !$param->is_optional)
                                    ) {
                                        unset($function_params[$k]);
                                    }
                                }
                            }
                            continue;
                        }

                        $atomic_arg_type = $arg_value_type->isSingleAtomic()
                            ? $arg_value_type->getSingleAtomic()
                            : null;
                        $packed_count = $atomic_arg_type ? self::getUnpackedCount($atomic_arg_type) : null;

                        if ($packed_count === null) {
                            $may_be_passed = true;
                        }

                        $packed_var_definite_args = $packed_count
                            ?? ($atomic_arg_type ? self::getLeastUnpackedArgs($atomic_arg_type) : 0);
                    } else {
                        //if we're not unpacking, we remove the first param
                        $packed_var_definite_args = 1;
                    }

                    $function_params = array_slice($function_params, $packed_var_definite_args);
                    continue;
                }

                foreach ($function_params as $k => $param) {
                    if ($param->name === $arg->name->name) {
                        unset($function_params[$k]);
                        continue;
                    }
                }
            }

            //we're now left with an array of params that were not passed.
            // If they're mandatory, throw an error. Otherwise, we compute the default value
            foreach (array_values($function_params) as $i => $param) {
                if (!$param->is_optional && !$param->is_variadic) {
                    if ($may_be_passed) {
                        continue;
                    }

                    IssueBuffer::maybeAdd(
                        new TooFewArguments(
                            'Too few arguments for ' . $callee
                            . ' - expecting ' . (
                                $param->name !== ''
                                    ? $param->name
                                    : 'parameter #' . ((int) array_search($param, $all_function_params, true) + 1)
                            ) . ' to be passed',
                            $code_location,
                            (string)$method_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                    continue;
                }

                // a type that names no template says nothing about them
                if (!$param->type || $param->is_variadic || !$template_result || LeafTypes::isLeafUnion($param->type)) {
                    continue;
                }

                $default_type = $param->resolveDefaultType($codebase->classlikes, $statements_analyzer);

                if ($default_type) {
                    // the template a conditional return type reads the parameter through stands for the argument
                    // itself: the default still binds it
                    $param_template = self::getGeneratedTemplate($param->type);
                    $declared_type = $param_template->as ?? $param->type;

                    // a default that is one of the own atomic types of the parameter (`null` for `T|null`) says
                    // nothing about a template that an argument bound already, and that has no default of its own
                    // to fall back to
                    if ($default_type->isSingleAtomic()
                        && !$declared_type->isSingleAtomic()
                        && isset($declared_type->getAtomicTypes()[$default_type->getSingleAtomic()->getKey()])
                        && array_all(
                            $declared_type->getTemplateTypes(),
                            static fn(TTemplateParam $template_type): bool
                                => !isset($function_storage->template_defaults[$template_type->param_name])
                                && isset(
                                    $template_result->lower_bounds[$template_type->param_name][
                                        $template_type->defining_class
                                    ],
                                ),
                        )
                    ) {
                        if ($param_template !== null) {
                            $template_result->lower_bounds[$param_template->param_name][
                                $param_template->defining_class
                            ][] = new TemplateBound($default_type, 0, $i);
                        }

                        continue;
                    }

                    TemplateStandinTypeReplacer::fillTemplateResult(
                        $param->type,
                        $template_result,
                        $codebase,
                        $statements_analyzer,
                        $default_type,
                        $i,
                        $context->self,
                        $context->calling_method_id ?: $context->calling_function_id,
                        true,
                    );
                }
            }
        }
    }

    /**
     * The sink of the value of each curl option that has one:
     *
     * - `ssrf` for the options choosing where a request goes, or the protocol it uses: a URL without a scheme uses
     *   CURLOPT_DEFAULT_PROTOCOL, and CURLOPT_REDIR_PROTOCOLS_STR lets a redirect read a local file.
     * - `header` for the ones curl writes as is into a request: a line break in a header, the request line or an FTP
     *   command adds others, or a whole other request, to what is sent. CURLOPT_QUOTE sends commands as they are,
     *   and CURLOPT_COOKIELIST adds cookies to the requests.
     * - `file` for the ones naming a file curl reads or writes: CURLOPT_COOKIEJAR writes what the server sends.
     * - `sleep` for the ones making curl throttle a transfer or wait longer for it.
     * - `callable` for the functions curl calls.
     *
     * Some options have several: a `file://` URL reads a local file, the request target sent to a proxy is the URL
     * the proxy fetches, and a unix socket is a file.
     *
     * The value of another option (a body, credentials curl encodes or checks, ...) can do none of these.
     */
    private const CURL_OPTION_SINKS = [
        'CURLOPT_URL' => TaintKind::INPUT_SSRF | TaintKind::INPUT_FILE,
        'CURLOPT_PORT' => TaintKind::INPUT_SSRF,
        'CURLOPT_DEFAULT_PROTOCOL' => TaintKind::INPUT_SSRF,
        'CURLOPT_PROTOCOLS_STR' => TaintKind::INPUT_SSRF,
        'CURLOPT_REDIR_PROTOCOLS_STR' => TaintKind::INPUT_SSRF,
        'CURLOPT_PROXY' => TaintKind::INPUT_SSRF,
        'CURLOPT_PROXYPORT' => TaintKind::INPUT_SSRF,
        'CURLOPT_PRE_PROXY' => TaintKind::INPUT_SSRF,
        'CURLOPT_NOPROXY' => TaintKind::INPUT_SSRF,
        'CURLOPT_CONNECT_TO' => TaintKind::INPUT_SSRF,
        'CURLOPT_RESOLVE' => TaintKind::INPUT_SSRF,
        'CURLOPT_DNS_SERVERS' => TaintKind::INPUT_SSRF,
        'CURLOPT_DNS_INTERFACE' => TaintKind::INPUT_SSRF,
        'CURLOPT_DNS_LOCAL_IP4' => TaintKind::INPUT_SSRF,
        'CURLOPT_DNS_LOCAL_IP6' => TaintKind::INPUT_SSRF,
        'CURLOPT_DOH_URL' => TaintKind::INPUT_SSRF,
        'CURLOPT_INTERFACE' => TaintKind::INPUT_SSRF,
        'CURLOPT_UNIX_SOCKET_PATH' => TaintKind::INPUT_SSRF | TaintKind::INPUT_FILE,
        'CURLOPT_ABSTRACT_UNIX_SOCKET' => TaintKind::INPUT_SSRF,
        'CURLOPT_HTTPHEADER' => TaintKind::INPUT_HEADER,
        'CURLOPT_PROXYHEADER' => TaintKind::INPUT_HEADER,
        'CURLOPT_CUSTOMREQUEST' => TaintKind::INPUT_HEADER,
        'CURLOPT_REQUEST_TARGET' => TaintKind::INPUT_HEADER | TaintKind::INPUT_SSRF,
        'CURLOPT_USERAGENT' => TaintKind::INPUT_HEADER,
        'CURLOPT_REFERER' => TaintKind::INPUT_HEADER,
        'CURLOPT_COOKIE' => TaintKind::INPUT_HEADER,
        'CURLOPT_COOKIELIST' => TaintKind::INPUT_HEADER,
        'CURLOPT_ENCODING' => TaintKind::INPUT_HEADER,
        'CURLOPT_ACCEPT_ENCODING' => TaintKind::INPUT_HEADER,
        'CURLOPT_RANGE' => TaintKind::INPUT_HEADER,
        'CURLOPT_XOAUTH2_BEARER' => TaintKind::INPUT_HEADER,
        'CURLOPT_AWS_SIGV4' => TaintKind::INPUT_HEADER,
        'CURLOPT_RTSP_STREAM_URI' => TaintKind::INPUT_HEADER,
        'CURLOPT_RTSP_SESSION_ID' => TaintKind::INPUT_HEADER,
        'CURLOPT_RTSP_TRANSPORT' => TaintKind::INPUT_HEADER,
        'CURLOPT_QUOTE' => TaintKind::INPUT_HEADER,
        'CURLOPT_PREQUOTE' => TaintKind::INPUT_HEADER,
        'CURLOPT_POSTQUOTE' => TaintKind::INPUT_HEADER,
        'CURLOPT_COOKIEFILE' => TaintKind::INPUT_FILE,
        'CURLOPT_COOKIEJAR' => TaintKind::INPUT_FILE,
        'CURLOPT_HSTS' => TaintKind::INPUT_FILE,
        'CURLOPT_ALTSVC' => TaintKind::INPUT_FILE,
        'CURLOPT_NETRC_FILE' => TaintKind::INPUT_FILE,
        'CURLOPT_CAINFO' => TaintKind::INPUT_FILE,
        'CURLOPT_CAPATH' => TaintKind::INPUT_FILE,
        'CURLOPT_CRLFILE' => TaintKind::INPUT_FILE,
        'CURLOPT_ISSUERCERT' => TaintKind::INPUT_FILE,
        'CURLOPT_SSLCERT' => TaintKind::INPUT_FILE,
        'CURLOPT_SSLKEY' => TaintKind::INPUT_FILE,
        'CURLOPT_PINNEDPUBLICKEY' => TaintKind::INPUT_FILE,
        'CURLOPT_PROXY_CAINFO' => TaintKind::INPUT_FILE,
        'CURLOPT_PROXY_CAPATH' => TaintKind::INPUT_FILE,
        'CURLOPT_PROXY_CRLFILE' => TaintKind::INPUT_FILE,
        'CURLOPT_PROXY_ISSUERCERT' => TaintKind::INPUT_FILE,
        'CURLOPT_PROXY_SSLCERT' => TaintKind::INPUT_FILE,
        'CURLOPT_PROXY_SSLKEY' => TaintKind::INPUT_FILE,
        'CURLOPT_PROXY_PINNEDPUBLICKEY' => TaintKind::INPUT_FILE,
        'CURLOPT_SSH_PRIVATE_KEYFILE' => TaintKind::INPUT_FILE,
        'CURLOPT_SSH_PUBLIC_KEYFILE' => TaintKind::INPUT_FILE,
        'CURLOPT_SSH_KNOWNHOSTS' => TaintKind::INPUT_FILE,
        'CURLOPT_MAX_RECV_SPEED_LARGE' => TaintKind::INPUT_SLEEP,
        'CURLOPT_MAX_SEND_SPEED_LARGE' => TaintKind::INPUT_SLEEP,
        'CURLOPT_TIMEOUT' => TaintKind::INPUT_SLEEP,
        'CURLOPT_TIMEOUT_MS' => TaintKind::INPUT_SLEEP,
        'CURLOPT_CONNECTTIMEOUT' => TaintKind::INPUT_SLEEP,
        'CURLOPT_CONNECTTIMEOUT_MS' => TaintKind::INPUT_SLEEP,
        'CURLOPT_EXPECT_100_TIMEOUT_MS' => TaintKind::INPUT_SLEEP,
        'CURLOPT_SERVER_RESPONSE_TIMEOUT' => TaintKind::INPUT_SLEEP,
        'CURLOPT_FTP_RESPONSE_TIMEOUT' => TaintKind::INPUT_SLEEP,
        'CURLOPT_ACCEPTTIMEOUT_MS' => TaintKind::INPUT_SLEEP,
        'CURLOPT_WRITEFUNCTION' => TaintKind::INPUT_CALLABLE,
        'CURLOPT_READFUNCTION' => TaintKind::INPUT_CALLABLE,
        'CURLOPT_HEADERFUNCTION' => TaintKind::INPUT_CALLABLE,
        'CURLOPT_PROGRESSFUNCTION' => TaintKind::INPUT_CALLABLE,
        'CURLOPT_XFERINFOFUNCTION' => TaintKind::INPUT_CALLABLE,
        'CURLOPT_DEBUGFUNCTION' => TaintKind::INPUT_CALLABLE,
        'CURLOPT_FNMATCH_FUNCTION' => TaintKind::INPUT_CALLABLE,
        'CURLOPT_PREREQFUNCTION' => TaintKind::INPUT_CALLABLE,
        'CURLOPT_SSH_HOSTKEYFUNCTION' => TaintKind::INPUT_CALLABLE,
        'CURLOPT_SEEKFUNCTION' => TaintKind::INPUT_CALLABLE,
    ];

    /**
     * The sinks of a curl option the analysis can't tell: any of CURL_OPTION_SINKS.
     */
    private const CURL_ANY_OPTION_SINKS = TaintKind::INPUT_SSRF
        | TaintKind::INPUT_HEADER
        | TaintKind::INPUT_FILE
        | TaintKind::INPUT_SLEEP
        | TaintKind::INPUT_CALLABLE;

    /**
     * The name of each of the sinks of CURL_OPTION_SINKS, for the nodes of addCurlOptionArraySinks().
     */
    private const CURL_SINK_NAMES = [
        TaintKind::INPUT_SSRF => 'ssrf',
        TaintKind::INPUT_HEADER => 'header',
        TaintKind::INPUT_FILE => 'file',
        TaintKind::INPUT_SLEEP => 'sleep',
        TaintKind::INPUT_CALLABLE => 'callable',
    ];

    /**
     * The sinks of the argument passed as the parameter at $param_offset of a call of $function_id. The value given
     * to curl_setopt() is the sink of its option (see CURL_OPTION_SINKS). An option the analysis can't tell may be
     * any of them. A `Location` header given to header() is a redirect (see getLocationHeaderSinks()). The keys of a
     * sealed array given to extract() are known, so they name no variable the input chooses (each variable gets
     * what the array holds under its name).
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @psalm-capabilities read-props
     */
    private static function getArgumentSinks(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        int $param_offset,
        array $args,
        array $function_params,
        int $sinks,
    ): int {
        if ($param_offset !== 0 && $param_offset !== 2) {
            return $sinks;
        }

        $function_id_lc = strtolower($function_id);

        if ($param_offset === 0
            && $function_id_lc === 'header'
            && ($header_arg = self::getArgForParam($args, $function_params, 'header'))
        ) {
            return self::getLocationHeaderSinks($statements_analyzer, $header_arg->value) ?? $sinks;
        }

        if ($param_offset === 0
            && $function_id_lc === 'extract'
            && NamedFunctionCallHandler::getExtractedArray($statements_analyzer, $args, $function_params)
        ) {
            return $sinks & ~TaintKind::INPUT_EXTRACT;
        }

        if ($param_offset !== 2
            || $function_id_lc !== 'curl_setopt'
            || ($option = self::getArgValueForParam($args, $function_params, 'option')) === null
        ) {
            return $sinks;
        }

        if (!$option instanceof PhpParser\Node\Expr\ConstFetch) {
            return self::CURL_ANY_OPTION_SINKS;
        }

        return self::CURL_OPTION_SINKS[strtoupper($option->name->toString())] ?? 0;
    }

    /**
     * What is passed as the parameter named $param_name: a named or a positional argument, or an item of an array
     * literal unpacked into the arguments. False if an unpacked argument the analysis can't read may pass it.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @psalm-mutation-free
     */
    private static function getArgValueForParam(
        array $args,
        array $function_params,
        string $param_name,
    ): PhpParser\Node\Expr|false|null {
        $param_offset = array_find_key(
            $function_params,
            static fn(FunctionLikeParameter $param): bool => $param->name === $param_name,
        );

        $position = 0;

        foreach ($args as $arg) {
            if ($arg->name !== null) {
                if ($arg->name->name === $param_name) {
                    return $arg->value;
                }

                continue;
            }

            if (!$arg->unpack) {
                if ($position++ === $param_offset) {
                    return $arg->value;
                }

                continue;
            }

            if (!$arg->value instanceof PhpParser\Node\Expr\Array_) {
                return false;
            }

            foreach ($arg->value->items as $item) {
                // a string key passes a named argument
                if ($item->unpack || $item->key !== null) {
                    return false;
                }

                if ($position++ === $param_offset) {
                    return $item->value;
                }
            }
        }

        return null;
    }

    /**
     * The sinks of a header given to header() that the analysis can tell is a `Location` header: its value is the URL
     * the client is sent to (`redirect` taint), where URL syntax can change the path, query or fragment
     * (`url_component` and `url_path` taints), apart from those a start fixing the server removes (see
     * ConcatAnalyzer::getTaintsRemovedAfterUrlOrigin()). The name of the header is fixed, and header() rejects a
     * line break, so it can't add another header. Null if it can be any header.
     *
     * @psalm-capabilities read-props
     */
    private static function getLocationHeaderSinks(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $header,
    ): ?int {
        $prefixes = ConcatAnalyzer::getLiteralPrefixes($statements_analyzer, $header);

        if ($prefixes === []) {
            return null;
        }

        $urls = [];

        foreach ($prefixes as $prefix) {
            if (preg_match('/^\s*location\s*:\s*(.*)$/is', $prefix, $matches) !== 1) {
                return null;
            }

            $urls[] = $matches[1] ?? '';
        }

        return (TaintKind::INPUT_REDIRECT | TaintKind::INPUT_URL_COMPONENT | TaintKind::INPUT_URL_PATH)
            & ~ConcatAnalyzer::getTaintsRemovedAfterUrlOrigins($urls);
    }

    /**
     * Makes the value of each option given to curl_setopt_array() the sink curl_setopt() makes it (see
     * CURL_OPTION_SINKS). The options array flows into the node of an option through a fetch of its key, so what
     * the array holds under another key doesn't reach it, but what it holds under a key the analysis can't tell
     * does. An option the curl extension doesn't define can't be given, but without the curl extension the key of
     * every option is unknown, so anything in the array reaches it.
     *
     * The node of an option flows into one node for each of its sinks, which flows into the sink: a value under a
     * key the analysis can't tell, which reaches every option, is reported once for each sink.
     */
    private static function addCurlOptionArraySinks(
        TaintFlowGraph $graph,
        Codebase $codebase,
        string $function_id,
        CodeLocation $code_location,
    ): void {
        $options_node = DataFlowNode::getForCallableArg('builtin', $function_id, 1, $code_location);
        $graph->addNode($options_node);

        $constants = $codebase->config->getPredefinedConstants();
        $has_curl = isset($constants['CURLOPT_URL']);
        $sink_nodes = [];
        $fetched_options = [];

        foreach (self::CURL_OPTION_SINKS as $option_name => $sinks) {
            $option = isset($constants[$option_name]) && is_int($constants[$option_name])
                ? $constants[$option_name]
                : null;

            // an alias of another option (CURLOPT_ENCODING, ...) is fetched with it
            if (($option === null && $has_curl) || isset($fetched_options[$option ?? $option_name])) {
                continue;
            }

            $fetched_options[$option ?? $option_name] = true;

            $option_node = DataFlowNode::getForCallableArg(
                'builtin',
                $function_id . '[' . $option_name . ']',
                1,
                $code_location,
            );
            $graph->addNode($option_node);
            $graph->addPath(
                $options_node,
                $option_node,
                $option !== null ? 'arrayvalue-fetch-\'' . $option . '\'' : 'arrayvalue-fetch',
            );

            foreach (self::CURL_SINK_NAMES as $sink => $sink_name) {
                if (($sinks & $sink) === 0) {
                    continue;
                }

                if (!isset($sink_nodes[$sink])) {
                    $sink_nodes[$sink] = DataFlowNode::getForCallableArg(
                        'builtin',
                        $function_id . '[' . $sink_name . ' options]',
                        1,
                        $code_location,
                    );
                    $graph->addNode($sink_nodes[$sink]);

                    $sink_node = DataFlowNode::getForCallableArg(
                        'builtin',
                        $function_id . '[' . $sink_name . ']',
                        1,
                        $code_location,
                        $sink,
                    );
                    $graph->addSink($sink_node);
                    $graph->addPath($sink_nodes[$sink], $sink_node, 'arg');
                }

                $graph->addPath($option_node, $sink_nodes[$sink], 'arg');
            }
        }
    }

    /**
     * The taints the values printf() or vprintf() is given can't print, by offset in $args: those of a string, for
     * the values a literal format only formats as numbers (see FunctionCallReturnTypeFetcher, which removes them
     * from what sprintf() returns)
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @return array<int, int>
     * @psalm-capabilities read-props
     */
    private static function getTaintsRemovedByPrintfFormat(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        array $args,
        array $function_params,
    ): array {
        $function_id = strtolower($function_id);

        if (($function_id !== 'printf' && $function_id !== 'vprintf')
            || !($format_arg = self::getArgForParam($args, $function_params, 'format'))
            || $format_arg->unpack
        ) {
            return [];
        }

        $format_type = $statements_analyzer->node_data->getType($format_arg->value);

        if (!$format_type || !$format_type->allStringLiterals() || $format_type->isFromTypeVariable()) {
            return [];
        }

        $formats = ConcatAnalyzer::getLiteralValues($format_type);
        $input_taints = $statements_analyzer->codebase->getInputTaints();

        if ($function_id === 'printf') {
            return FunctionCallReturnTypeFetcher::getTaintsRemovedBySprintfFormats($formats, $args, $input_taints);
        }

        // the values of vprintf() are one array, which may be passed before a named format
        $values_arg = self::getArgForParam($args, $function_params, 'values');
        $values_offset = $values_arg ? array_search($values_arg, $args, true) : false;

        if (!$values_arg || $values_arg->unpack || $values_offset === false) {
            return [];
        }

        // the array holds the values of every conversion
        return FunctionCallReturnTypeFetcher::getArgsSprintfFormatsAsStrings($formats) === []
            ? [$values_offset => $input_taints & ~TaintKind::NUMERIC_ONLY]
            : [];
    }

    /**
     * print_r() and var_export() return what they would output when their second argument is true: they output
     * nothing then, so their output sinks don't apply.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    private static function returnsInsteadOfOutputting(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        array $args,
    ): bool {
        $function_id = strtolower($function_id);
        if ($function_id !== 'print_r' && $function_id !== 'var_export') {
            return false;
        }

        $return_arg = self::getArgByPositionOrName($args, 1, 'return', stop_at_unpack: false);

        $return_type = $return_arg ? $statements_analyzer->node_data->getType($return_arg->value) : null;

        return $return_type !== null && $return_type->isTrue();
    }

    /**
     * What a parameter of the callback of array_map() takes, given the type inferred for it from the array at its
     * position
     *
     * @param array<int, PhpParser\Node\Arg> $args
     */
    private static function getArrayMapElementType(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        int $param_offset,
        FunctionLikeParameter $param_storage,
        Union $element_type,
    ): ?Union {
        if (self::takesElementsOfSeveralArrays($args, $param_offset, $param_storage)) {
            $element_type = self::getElementTypeOfSeveralArrays(
                $statements_analyzer,
                $args,
                $param_offset,
                $param_storage,
            );
        }

        // with several arrays (or an unpacked one), array_map() gives null for the elements a shorter array lacks:
        // a param declared nullable is not narrowed to the elements
        if ($element_type
            && (count($args) > 2 || array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack))
            && $param_storage->signature_type?->isNullable()
            && !$element_type->isNullable()
            && !$element_type->hasMixed()
        ) {
            return $element_type->getBuilder()->addType(new TNull())->freeze();
        }

        if ($element_type === null) {
            return null;
        }

        $array_args = $args;
        unset($array_args[0]);

        foreach ($array_args as $i => $array_arg) {
            if (($i === $param_offset + 1 || ($param_storage->is_variadic && $i > $param_offset))
                && ArrayMapReturnTypeProvider::isPadded($statements_analyzer, $array_arg, $array_args)
            ) {
                // a param declared with a type that doesn't take the null keeps that type
                return $param_storage->signature_type === null
                    || $param_storage->signature_type->hasMixed()
                    || $param_storage->signature_type->isNullable()
                        ? Type::combineUnionTypes($element_type, Type::getNull())
                        : null;
            }
        }

        return $element_type;
    }
}
