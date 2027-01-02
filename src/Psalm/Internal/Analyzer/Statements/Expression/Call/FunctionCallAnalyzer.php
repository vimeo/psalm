<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\AlgebraAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\ExperimentalCodeUse;
use Psalm\Internal\Analyzer\ExtensionRequirementAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\PurityWildcardInference;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\AtomicMethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\ExistingAtomicMethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MissingMethodCallHandler;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\ReturnsThisAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\StaticMethod\AtomicStaticCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CloneAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\IntMaskComparisonAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ObjectHandOffAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ThrowAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnusedAssignmentRemover;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CliOutput;
use Psalm\Internal\Codebase\Functions;
use Psalm\Internal\Codebase\ImpureFunctionsList;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\PurityWildcardPaths;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateKeyOrValueOf;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Internal\TypeVisitor\AmbiguousTemplateRemover;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\DeprecatedFunction;
use Psalm\Issue\ExperimentalFunction;
use Psalm\Issue\ImpureFunctionCall;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\InternalClass;
use Psalm\Issue\InternalFunction;
use Psalm\Issue\InvalidArrayOffset;
use Psalm\Issue\InvalidFunctionCall;
use Psalm\Issue\MissingStrictParameter;
use Psalm\Issue\MixedFunctionCall;
use Psalm\Issue\NullFunctionCall;
use Psalm\Issue\PossiblyInvalidFunctionCall;
use Psalm\Issue\PossiblyNullFunctionCall;
use Psalm\Issue\TooManyArguments;
use Psalm\Issue\UnusedFunctionCall;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualFuncCall;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualPipeValue;
use Psalm\Node\Expr\VirtualStaticCall;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Node\Scalar\VirtualString;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualIdentifier;
use Psalm\Plugin\EventHandler\Event\AfterEveryFunctionCallAnalysisEvent;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\Possibilities;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Reconciler;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_shift;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function max;
use function reset;
use function spl_object_id;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strtolower;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class FunctionCallAnalyzer extends CallAnalyzer
{
    /**
     * Builtins whose comparisons AssertionFinder turns into assertions on their arguments (`count($a) > 0`,
     * `strlen($s) === 0`, `gettype($x) === 'string'`), which it would no longer make for a remembered call
     */
    private const ARGUMENT_ASSERTING_BUILTINS = [
        'count' => true,
        'sizeof' => true,
        'strlen' => true,
        'mb_strlen' => true,
        'gettype' => true,
        'get_debug_type' => true,
        'get_class' => true,
        'preg_match' => true,
    ];

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        Context $context,
        ?TemplateResult $template_result = null,
    ): bool {
        $union_receiver_assertions = $context->union_receiver_assertions;
        $may_have_effect = true;

        try {
            return self::analyzeCall($statements_analyzer, $stmt, $context, $template_result, $may_have_effect);
        } finally {
            UnusedAssignmentRemover::markCall($statements_analyzer, $context, $stmt, $may_have_effect);

            // of the call of one of several callables
            if ($context->union_receiver_assertions !== $union_receiver_assertions) {
                $context->union_receiver_assertions?->endCall($context, $statements_analyzer->codebase);
            }
        }
    }

    /**
     * @param bool $may_have_effect set to false once the call is known to do nothing but return a value
     * @psalm-suppress ComplexMethod
     */
    private static function analyzeCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        Context $context,
        ?TemplateResult $template_result,
        bool &$may_have_effect,
    ): bool {
        $function_name = $stmt->name;

        $codebase = $statements_analyzer->codebase;

        $code_location = new CodeLocation($statements_analyzer, $stmt);
        $config = $codebase->config;

        $is_first_class_callable = $stmt->isFirstClassCallable();

        $real_stmt = $stmt;

        if ($function_name instanceof PhpParser\Node\Name) {
            $stmt = BuiltinCallArguments::getPositionalCall($statements_analyzer, $stmt, $function_name, $context);
        }

        $args = $is_first_class_callable ? [] : $stmt->getArgs();

        $passes_list_references = false;
        // what the callees of a union other than the named function return, null when it is the only one
        $other_callees_type = null;
        // the params of the callees of a union whose params aren't those of the call, and whether one has none known
        $other_callees_params = [];
        $has_unknown_callee = false;

        if ($function_name instanceof PhpParser\Node\Name
            && !$is_first_class_callable
            && isset($args[0])
            && !$args[0]->unpack
        ) {
            $original_function_id = strtolower(implode('\\', $function_name->getParts()));

            // PHP 8.5 clone(...) form: parsed as a FuncCall, not Clone_, so route it in.
            if ($original_function_id === 'clone') {
                return CloneAnalyzer::analyzeFuncCall($statements_analyzer, $stmt, $context);
            }

            $builtin_function = $codebase->functions->getCalledFunctionAmong(
                $function_name,
                $statements_analyzer,
                ['call_user_func', 'call_user_func_array', 'is_null'],
            );

            if ($builtin_function === 'is_null' && $args[0]->value instanceof PhpParser\Node\Expr\PropertyFetch) {
                $args[0]->value->setAttribute(InstancePropertyFetchAnalyzer::COMPARED_TO_NULL, true);
            }

            if ($builtin_function === 'call_user_func') {
                $other_args = array_slice($args, 1);

                $function_name = $args[0]->value;

                $stmt = new VirtualFuncCall(
                    $function_name,
                    $other_args,
                    $stmt->getAttributes(),
                );
            }

            if ($builtin_function === 'call_user_func_array' && isset($args[1])) {
                $function_name = $args[0]->value;

                $list = $args[1]->value;

                // a literal list with a reference (`[&$a, $b]`) is the call `f($a, $b)`: as an unpacked array the
                // variable would be turned into mixed and its by-reference parameter would get no variable
                $passes_list_references = $list instanceof PhpParser\Node\Expr\Array_
                    && array_all(
                        $list->items,
                        static fn(PhpParser\Node\ArrayItem $item): bool => !$item->unpack && $item->key === null,
                    )
                    && array_any(
                        $list->items,
                        static fn(PhpParser\Node\ArrayItem $item): bool => $item->byRef,
                    );

                $stmt = new VirtualFuncCall(
                    $function_name,
                    $passes_list_references
                        ? array_map(
                            static fn(PhpParser\Node\ArrayItem $item): VirtualArg => new VirtualArg(
                                $item->value,
                                $item->byRef,
                                false,
                                [ArgumentAnalyzer::GIVEN_BY_CODE_ATTRIBUTE => true] + $item->getAttributes(),
                            ),
                            $list->items,
                        )
                        : [new VirtualArg($list, false, true, [ArgumentAnalyzer::GIVEN_BY_CODE_ATTRIBUTE => true])],
                    $stmt->getAttributes(),
                );
            }
        }

        if ($function_name instanceof PhpParser\Node\Expr) {
            // of an earlier analysis of the call, as of the condition of a `do`
            $previous_type = $statements_analyzer->node_data->getType($real_stmt);

            $function_call_info = self::getAnalyzeNamedExpression(
                $statements_analyzer,
                $stmt,
                $real_stmt,
                $function_name,
                $context,
            );

            $other_callees_params = $function_call_info->other_callees_params;
            $has_unknown_callee = $function_call_info->has_unknown_callee;

            if ($function_call_info->has_callable) {
                if ($function_call_info->new_function_name) {
                    // the arguments are analysed with the params of the function the callee names
                    $other_callees_params[] = $function_call_info->function_params;
                } elseif ($function_call_info->function_params === null) {
                    $has_unknown_callee = true;
                }
            }

            $unnamed_callees_type = $statements_analyzer->node_data->getType($real_stmt);

            if ($unnamed_callees_type === null) {
                $statements_analyzer->node_data->setType($real_stmt, Type::getMixed());
            } elseif ($unnamed_callees_type === $previous_type) {
                $unnamed_callees_type = null;
            }

            if ($function_call_info->new_function_name) {
                // a literal callable string: from here on it is a call of the named function
                $function_name = $function_call_info->new_function_name;

                if (!$is_first_class_callable) {
                    $other_callees_type = self::addTypeOfOtherFunctions(
                        $statements_analyzer,
                        $context,
                        $stmt,
                        $function_call_info,
                        $unnamed_callees_type,
                    );
                }

                $named_function_id = strtolower(implode('\\', $function_name->getParts()));

                // also a builtin the PHP running Psalm lacks
                if ($codebase->functions->functionExists($statements_analyzer, $named_function_id)
                    || InternalCallMapHandler::inCallMap($named_function_id)
                ) {
                    $function_call_info->checked_method = null;
                    self::handleNamedFunction(
                        $statements_analyzer,
                        $stmt,
                        $real_stmt,
                        $function_name,
                        $context,
                        $code_location,
                        $function_call_info,
                    );

                    if (!$function_call_info->function_exists) {
                        return true;
                    }
                } else {
                    // an unknown function may do anything
                    $function_call_info->addCallable(Capabilities::ALL);
                    self::addToTypeOfCall($statements_analyzer, $real_stmt, null);

                    $statements_analyzer->signalMutation(
                        Capabilities::ALL,
                        $context,
                        'function call on unknown function',
                        ImpureFunctionCall::class,
                        $stmt,
                    );
                }
            }
        } else {
            $function_call_info = new FunctionCallInfo();
            self::handleNamedFunction(
                $statements_analyzer,
                $stmt,
                $real_stmt,
                $function_name,
                $context,
                $code_location,
                $function_call_info,
            );

            if (!$function_call_info->function_exists) {
                return true;
            }
        }

        if ($function_name instanceof PhpParser\Node\Expr && !$is_first_class_callable) {
            $callee_type = $statements_analyzer->node_data->getType($function_name);
            $generic_signature = self::getGenericCallableSignature(
                $statements_analyzer,
                $context,
                $callee_type,
            ) ?? self::getCallableTemplateSignature($codebase, $callee_type, $function_call_info);

            if ($generic_signature !== null) {
                [
                    $function_call_info->function_params,
                    $function_call_info->callable_return_type,
                    $function_call_info->callable_template_types,
                ] = $generic_signature;
            }
        }

        $function_storage = $function_call_info->function_storage;

        // record the uses of user functions, as Methods::methodExists() does for methods: the method-level cache
        // of the language server re-analyses the callers of a function whose signature changed through them
        if ($function_storage !== null
            && $function_storage->location !== null
            && $function_call_info->function_id !== null
        ) {
            $codebase->addReferenceToFunctionLike(
                strtolower($function_call_info->function_id),
                $codebase->collect_locations ? new CodeLocation($statements_analyzer, $stmt->name) : null,
                $context,
                $context->insideUse(),
                $statements_analyzer->getFilePath(),
            );
        }

        // a function requiring an instance of a class with @psalm-cli-only-instances is called with one: from the
        // command line
        if ($function_storage !== null
            && $function_storage->cli_only
            && $function_call_info->function_id !== null
            && !CliOutput::requiresCliOnlyInstance($codebase, $function_storage)
        ) {
            CliOutput::checkCall(
                $statements_analyzer,
                $context,
                'function ' . ($function_storage->cased_name ?? $function_call_info->function_id) . '()',
                $code_location,
            );
        }

        $set_inside_conditional = false;
        $arguments_analyzed = true;
        $context_before_arguments = null;
        $was_inside_assert = $context->inside_assert;
        $is_assert = $function_name instanceof PhpParser\Node\Name
            && strtolower((string) $function_call_info->function_id) === 'assert';

        if ($is_assert) {
            $context->inside_assert = true;

            if (!$context->inside_conditional) {
                $context->inside_conditional = true;
                $set_inside_conditional = true;
            }
        }

        if (!$template_result) {
            $template_result = new TemplateResult([], []);
        }

        // the bounds given by the call this one is an argument of
        $context_lower_bounds = $template_result->lower_bounds;

        if (!$is_first_class_callable) {
            $template_result->template_types += $function_call_info->callable_template_types;

            $template_result->conditional_return_context = $function_call_info->function_storage->return_type ?? null;

            if (isset($function_call_info->function_storage->template_types)) {
                $template_result->template_types += $function_call_info->function_storage->template_types ?: [];
            }

            // the `__invoke()` call of an invoked object analysed the arguments, and no other callee needs them
            $analyzes_arguments = !$function_call_info->arguments_counted
                || $function_call_info->function_params !== null;

            $union_receiver_assertions = UnionReceiverAssertions::forArguments($stmt->getArgs(), $context);

            // one of several callees: the arguments are analysed again, but counted once
            $analyzer = $codebase->analyzer;
            $file_path = $statements_analyzer->getFilePath();
            $original_mixed_counts = $analyzer->getMixedCountsForFile($file_path);

            if ($union_receiver_assertions !== null) {
                // a callee of unknown params gives the closures no type, as the call does when it has no params
                if ($has_unknown_callee && (!$analyzes_arguments || $function_call_info->function_params !== null)) {
                    $other_callees_params[] = null;
                }

                // the closures given to the call take the parameters each of the other callees gives them too: the
                // arguments are evaluated once, with those of the last callee
                foreach ($other_callees_params as $callee_params) {
                    $callee_context = clone $context;
                    $union_receiver_assertions->startCallee($callee_context);

                    ArgumentsAnalyzer::analyze(
                        $statements_analyzer,
                        $stmt->getArgs(),
                        $callee_params,
                        null,
                        $callee_context,
                        clone $template_result,
                    );

                    $analyzer->setMixedCountsForFile($file_path, $original_mixed_counts);
                }
            }

            if ($analyzes_arguments) {
                UnionReceiverAssertions::forCall($stmt, $context)?->startLastCallee($context);

                if ($function_call_info->checked_method !== null
                    && $statements_analyzer->getTaintFlowGraphWithSuppressed() !== null
                ) {
                    $context_before_arguments = clone $context;
                }

                $arguments_analyzed = $function_call_info->checked_method !== null
                    ? self::checkCallableMethodArgs(
                        $statements_analyzer,
                        $context,
                        $stmt->getArgs(),
                        $code_location,
                        ...$function_call_info->checked_method,
                    )
                    : ArgumentsAnalyzer::analyze(
                        $statements_analyzer,
                        $stmt->getArgs(),
                        $function_call_info->function_params,
                        $function_call_info->function_id,
                        $context,
                        $template_result,
                    ) !== false;

                if ($function_call_info->arguments_counted) {
                    $analyzer->setMixedCountsForFile($file_path, $original_mixed_counts);
                }
            }
        }

        $context->inside_assert = $was_inside_assert;

        if ($set_inside_conditional) {
            $context->inside_conditional = false;
        }

        $function_callable = null;

        if (!$is_first_class_callable
            && $function_name instanceof PhpParser\Node\Name
            && $function_call_info->function_id
        ) {
            // a stub that declares no return type keeps the callmap's
            if ($function_call_info->in_call_map
                && (!$function_call_info->is_stubbed || !$function_call_info->function_storage?->return_type)
            ) {
                $function_callable = InternalCallMapHandler::getCallableFromCallMapById(
                    $codebase,
                    $function_call_info->function_id,
                    $stmt->getArgs(),
                    $statements_analyzer->node_data,
                );

                if (!$function_call_info->is_stubbed && !$function_call_info->function_params_from_provider) {
                    $function_call_info->function_params = $function_callable->params;
                }
            }
        }

        $already_inferred_lower_bounds = $template_result->lower_bounds;

        $template_result = new TemplateResult($function_call_info->callable_template_types, []);

        // do this here to allow closure param checks
        if (!$is_first_class_callable && $function_call_info->function_params !== null) {
            CliOutput::markPrintedArgs(
                $statements_analyzer,
                $context,
                $function_call_info->function_id,
                $stmt->getArgs(),
            );

            if ($arguments_analyzed && $function_call_info->checked_method === null) {
                ArgumentsAnalyzer::checkArgumentsMatch(
                    $statements_analyzer,
                    $stmt->getArgs(),
                    $function_call_info->function_id,
                    $function_call_info->function_params,
                    $function_call_info->function_storage,
                    null,
                    $template_result,
                    $code_location,
                    $context,
                );
            }
        }

        foreach ($function_call_info->closure_argument_checks as [$closure_params, $closure_capabilities]) {
            GlobalStateAnalyzer::checkArguments(
                $statements_analyzer,
                $context,
                $stmt->getArgs(),
                $closure_params,
                $closure_capabilities,
                ImpureFunctionCall::class,
                'the closure',
            );
        }

        if ($passes_list_references) {
            self::forgetVarsPassedByReferenceToUnknownParams(
                $statements_analyzer,
                $stmt->getArgs(),
                $function_call_info,
                $context,
            );
        }

        // `[$this, 'init']()` and `call_user_func([$this, 'init'])` call the method after their arguments, as
        // `$this->init()` does
        if ($context->collect_initializations
            && !$is_first_class_callable
            && ($method_name = self::getMethodOfThisCalled($function_name)) !== null
            && ($source = $statements_analyzer->getSource()) instanceof FunctionLikeAnalyzer
        ) {
            CallAnalyzer::collectSpecialInformation($source, $method_name, $context);
        }

        // after the arguments, which may themselves give back `$this`
        ReturnsThisAnalyzer::markFuncCallReturningThis(
            $codebase,
            $real_stmt,
            $function_call_info->function_storage,
            $is_first_class_callable ? [] : $stmt->getArgs(),
            $template_result,
        );

        // the builtin called by name
        $builtin_id = $function_call_info->in_call_map && $function_call_info->function_id !== null
            ? strtolower($function_call_info->function_id)
            : null;

        if (!$is_first_class_callable
            && $function_call_info->function_id !== null
            && ($function_call_info->in_call_map || $function_call_info->is_stubbed)
        ) {
            IntMaskComparisonAnalyzer::analyzeSearch(
                $statements_analyzer,
                $stmt,
                $function_call_info->function_id,
                $code_location,
            );
        }

        if (!$is_first_class_callable
            && ($builtin_id === 'array_key_exists' || $builtin_id === 'key_exists')
        ) {
            self::checkArrayKeyExistsKey($statements_analyzer, $stmt);
        }

        CallAnalyzer::checkTemplateResult(
            $statements_analyzer,
            $template_result,
            $code_location,
            $function_call_info->function_id,
            $context,
        );

        // the arguments are matched without the bounds of the outer call, which would reject those of another type:
        // both count here. A constraint standing for a missing bound says nothing about the template
        foreach ($already_inferred_lower_bounds as $template_name => $bounds_by_class) {
            foreach ($bounds_by_class as $defining_class => $bounds) {
                $matched_bounds = array_filter(
                    $template_result->lower_bounds[$template_name][$defining_class] ?? [],
                    static fn(TemplateBound $bound): bool => !$bound->from_constraint_fallback,
                );

                if ($matched_bounds === [] || isset($context_lower_bounds[$template_name][$defining_class])) {
                    $template_result->lower_bounds[$template_name][$defining_class] = [...$bounds, ...$matched_bounds];
                }
            }
        }

        if ($function_call_info->callable_return_type !== null) {
            $statements_analyzer->node_data->setType(
                $real_stmt,
                self::getCallableReturnType(
                    $codebase,
                    self::getFuncNumArgs($stmt->getArgs(), $function_call_info->function_params ?? []),
                    $function_call_info->callable_return_type,
                    $function_call_info->callable_template_types,
                    $template_result,
                    $function_call_info->callable_template_defaults,
                ),
            );
        }

        if ($function_name instanceof PhpParser\Node\Name && $function_call_info->function_id) {
            $stmt_type = FunctionCallReturnTypeFetcher::fetch(
                $statements_analyzer,
                $codebase,
                $stmt,
                $function_name,
                $function_call_info->function_id,
                $function_call_info->in_call_map,
                $function_call_info->is_stubbed,
                $function_call_info->function_storage,
                $function_callable,
                $template_result,
                $context,
                $arguments_analyzed,
            );

            if ($function_call_info->function_storage?->has_yield
                || $function_call_info->function_storage?->returns_fresh
            ) {
                // a generator function always returns a new generator, and `@psalm-return-fresh` a new object:
                // nothing else holds it
                $stmt_type = $stmt_type->setProperties(['reference_free' => true]);
            }

            if ($other_callees_type !== null) {
                $stmt_type = Type::combineUnionTypes($stmt_type, $other_callees_type, $codebase);
            }

            // the result of a pure function called with the same arguments is the same every time: what is known
            // about it (`if (lookup('a') !== null)`) holds for the next call
            if (!$is_first_class_callable
                && ($call_var_id = ExpressionIdentifier::getFunctionCallId(
                    $stmt,
                    $function_call_info->function_params ?? [],
                )) !== null
                && self::isMemoizable($statements_analyzer, $codebase, $stmt, $stmt_type, $function_call_info)
            ) {
                if (isset($context->vars_in_scope[$call_var_id])) {
                    // both types describe the same value: the remembered one keeps what conditions told about it,
                    // this one what they told about the arguments since, and the data flow of this call
                    $stmt_type = (Type::intersectUnionTypes(
                        $context->vars_in_scope[$call_var_id],
                        $stmt_type,
                        $codebase,
                    ) ?? $stmt_type)
                        ->setPossiblyUndefined(false)
                        ->setParentNodes($stmt_type->parent_nodes);
                } else {
                    $context->vars_in_scope[$call_var_id] = $stmt_type;
                }

                // read as a variable is: a condition reports a check of it that always or never holds
                $context->cond_referenced_var_ids[$call_var_id] = true;

                // on the call as written, which conditions read: its arguments may be named
                $real_stmt->setAttribute('function_call_id', $call_var_id);
            } elseif ($real_stmt->getAttribute('function_call_id') !== null) {
                // an earlier analysis of the call, as for another class using the trait, had arguments of other types
                $real_stmt->setAttribute('function_call_id', null);
            }

            // not remembered: the next call may be where the check doesn't hold
            if (!$is_first_class_callable && $function_call_info->function_id === 'explode') {
                $stmt_type = FunctionCallReturnTypeFetcher::getExplodedType(
                    $statements_analyzer,
                    $stmt,
                    $stmt_type,
                    $context,
                );
            }

            $statements_analyzer->node_data->setType($real_stmt, $stmt_type);

            // PHP still runs what follows a call that only a docblock says has no value (`intval($never)`)
            if (ScopeAnalyzer::neverReturns($stmt_type)) {
                $context->has_returned = true;
                ThrowAnalyzer::addThrowToTries($statements_analyzer->codebase, $context, null);
                ClosureAnalyzer::addCapturedByRefTypesAtExit($statements_analyzer, $context);
            }

            if ($config->eventDispatcher->after_every_function_checks !== []) {
                $config->eventDispatcher->dispatchAfterEveryFunctionCallAnalysis(
                    new AfterEveryFunctionCallAnalysisEvent(
                        $stmt,
                        $function_call_info->function_id,
                        $context,
                        $statements_analyzer,
                        $codebase,
                    ),
                );
            }

            if ($is_first_class_callable) {
                self::checkDeprecatedOrInternalFunction(
                    $statements_analyzer,
                    $function_call_info,
                    $code_location,
                    $context,
                );

                NamedFunctionCallHandler::checkForbiddenFunction(
                    $statements_analyzer,
                    $stmt,
                    strtolower($function_call_info->function_id),
                );

                return true;
            }
        }

        if ($is_first_class_callable) {
            $type_provider = $statements_analyzer->getNodeTypeProvider();
            $closure_types = [];

            if ($input_type = $type_provider->getType($function_name)) {
                foreach ($input_type->getAtomicTypes() as $atomic_type) {
                    // a closure keeps the function or method it was made from
                    if ($atomic_type instanceof TClosure) {
                        $closure_types[] = $atomic_type;

                        continue;
                    }

                    $candidate_callable = CallableTypeComparator::getCallableFromAtomic(
                        $codebase,
                        $atomic_type,
                        null,
                        $statements_analyzer,
                        $context,
                    );

                    if ($candidate_callable) {
                        $closure_types[] = new TClosure(
                            $candidate_callable->params,
                            $candidate_callable->return_type,
                            $candidate_callable->purity,
                            templates: $candidate_callable->templates,
                        );
                    }
                }
            }

            if ($closure_types !== []) {
                $stmt_type = TypeCombiner::combine($closure_types, $codebase);
            } else {
                $stmt_type = Type::getClosure();
            }

            $statements_analyzer->node_data->setType($real_stmt, $stmt_type);

            return true;
        }

        foreach ($function_call_info->callable_ids as $callable_id => $_) {
            FunctionCallReturnTypeFetcher::taintCallableReturnType(
                $statements_analyzer,
                $stmt,
                $real_stmt,
                $callable_id,
                $context,
            );
        }

        // the variable may still hold what the parameter was given, next to the callables assigned to it
        $param_nodes = FunctionCallReturnTypeFetcher::taintCallableParamCall(
            $statements_analyzer,
            $stmt,
            $real_stmt,
            $context,
        );

        self::taintCallOfUnknownCallable(
            $statements_analyzer,
            $stmt,
            $real_stmt,
            array_keys($function_call_info->callable_ids),
        );

        FunctionCallReturnTypeFetcher::taintUnknownClosureParams(
            $statements_analyzer,
            $stmt,
            $param_nodes,
            $function_call_info->callable_ids !== [],
        );

        // also those of a union whose last callable is a named function
        if ($stmt->name instanceof PhpParser\Node\Expr) {
            self::taintCallableMethods(
                $statements_analyzer,
                $context,
                $stmt,
                $real_stmt,
                $stmt->name,
                $function_call_info,
                $context_before_arguments,
            );
        }

        foreach ($function_call_info->defined_constants as $const_name => $const_type) {
            $context->constants[$const_name] = $const_type;
            $context->vars_in_scope[$const_name] = $const_type;
        }

        if ($stmt->name instanceof PhpParser\Node\Expr) {
            // a called closure may write properties of what it captured, a called method those of its object
            CallAnalyzer::forgetPropertiesWrittenByCallable($statements_analyzer, $context, $stmt->name);

            // a called closure may write what it captured by reference
            ClosureAnalyzer::addTypesWrittenByCall(
                $statements_analyzer,
                $context,
                $stmt->name,
                $function_call_info->closure_written_var_ids,
            );
        }

        if ($function_name instanceof PhpParser\Node\Expr
            && $statements_analyzer->node_data->getType($real_stmt)?->isNever()
        ) {
            ThrowAnalyzer::addThrowToTries($codebase, $context, null);
        }

        foreach ($function_call_info->closure_written_var_ids as $var_id => $_) {
            $context->removeVarFromConflictingClauses(
                $var_id,
                $context->vars_in_scope[$var_id] ?? null,
                $statements_analyzer,
            );
        }

        self::forgetWhatCallablesMayWrite(
            $context,
            $config,
            $function_call_info->callable_capabilities,
            $function_call_info->kept_memoized_results ?? [],
        );

        if ($function_call_info->function_storage instanceof FunctionStorage && !$stmt->isFirstClassCallable()) {
            CallAnalyzer::forgetStaticPropertiesWrittenByFunctionLike(
                $statements_analyzer,
                $context,
                $function_call_info->function_storage,
                null,
            );
        }

        if ($function_call_info->function_storage) {
            GlobalAnalyzer::readGlobalsWrittenBy(
                $statements_analyzer,
                $context,
                $function_call_info->function_storage,
                $stmt->getArgs(),
            );
        }

        if ($function_call_info->function_id !== null
            && isset(GlobalAnalyzer::FUNCTIONS_RUNNING_HANDLERS[strtolower($function_call_info->function_id)])
        ) {
            GlobalAnalyzer::forgetGlobals($statements_analyzer, $context, $stmt->getArgs());
        }

        if ($is_assert && $other_callees_type === null && isset($stmt->getArgs()[0])) {
            self::processAssertFunctionEffects(
                $statements_analyzer,
                $codebase,
                $stmt,
                $stmt->getArgs()[0],
                $context,
            );
        }

        if ($codebase->store_node_types
            && !$context->collect_initializations
            && ($stmt_type = $statements_analyzer->node_data->getType($real_stmt))
        ) {
            $codebase->analyzer->addNodeType(
                $statements_analyzer->getFilePath(),
                $stmt,
                $stmt_type->getId(),
            );
        }

        // the calls a switch case is compared with aren't in the code
        if (!$stmt->getAttribute('switchCaseCondition')) {
            self::checkFunctionCallPurity(
                $statements_analyzer,
                $codebase,
                $stmt,
                $real_stmt,
                $function_name,
                $function_call_info,
                $context,
                $template_result,
                $other_callees_type !== null,
                $may_have_effect,
            );
        }

        if ($function_call_info->function_storage !== null) {
            // the list says what a builtin does, its stub doesn't
            $listed_capabilities = $builtin_id !== null
                ? ImpureFunctionsList::getCapabilities($builtin_id)
                : Capabilities::NONE;

            CallAnalyzer::forgetArgumentPropertiesWrittenByCallee(
                $statements_analyzer,
                $context,
                $function_call_info->function_storage,
                $stmt->getArgs(),
                $listed_capabilities !== Capabilities::NONE ? $listed_capabilities : null,
            );
        }

        if ($builtin_id !== null) {
            CallAnalyzer::forgetArgumentsWrittenByBuiltin(
                $statements_analyzer,
                $context,
                $builtin_id,
                $stmt->getArgs(),
            );
        }

        self::checkFunctionNoDiscard(
            $statements_analyzer,
            $function_name,
            $function_call_info,
            $context,
        );

        // the builtin called by name, and those a called closure was made from (`$f = in_array(...)`)
        $callee_ids = $function_call_info->callable_ids;

        if ($builtin_id !== null) {
            $callee_ids[$builtin_id] = true;
        }

        foreach ($callee_ids as $callee_id => $_) {
            if (isset(BuiltinStringConversionAnalyzer::LOOSE_SEARCH_ARGS[$callee_id])) {
                self::checkStrictParameter(
                    $statements_analyzer,
                    $stmt,
                    $callee_id,
                    BuiltinStringConversionAnalyzer::LOOSE_SEARCH_ARGS[$callee_id][1],
                );
            }
        }

        if ($builtin_id !== null) {
            BuiltinStringConversionAnalyzer::analyze($statements_analyzer, $stmt, $context, $builtin_id);
        }

        // another callee of the union may not assert anything
        if ($function_call_info->function_storage && $other_callees_type === null) {
            $function_storage = $function_call_info->function_storage;
            // the conditions holding the call look these assertions up by the call written in them
            $written_stmt = $stmt->name === $real_stmt->name ? $real_stmt : $stmt;

            if ($function_storage->assertions && $function_name instanceof PhpParser\Node\Name) {
                self::applyAssertionsToContext(
                    $function_name,
                    null,
                    self::resolveStaticPropertyAssertionClasses(
                        self::getAssertionsOnArgs(
                            self::markUnknownClasses(
                                $function_storage->assertions,
                                $template_result,
                                $written_stmt,
                                $function_storage,
                            ),
                            $function_storage,
                            $stmt->getArgs(),
                            $statements_analyzer->node_data,
                            $context->strict_types,
                            $context,
                            $codebase,
                        ),
                        $codebase,
                        $context,
                        null,
                        null,
                    ),
                    $stmt->getArgs(),
                    $template_result,
                    $context,
                    $statements_analyzer,
                );
            }

            if ($function_storage->if_true_assertions) {
                $statements_analyzer->node_data->setIfTrueAssertions(
                    $written_stmt,
                    self::getConditionalAssertions(
                        $statements_analyzer,
                        $context,
                        $written_stmt,
                        $function_storage,
                        $function_storage->if_true_assertions,
                        $template_result,
                    ),
                );
            }

            if ($function_storage->if_false_assertions) {
                $statements_analyzer->node_data->setIfFalseAssertions(
                    $written_stmt,
                    self::getConditionalAssertions(
                        $statements_analyzer,
                        $context,
                        $written_stmt,
                        $function_storage,
                        $function_storage->if_false_assertions,
                        $template_result,
                    ),
                );
            }
        }

        self::checkDeprecatedOrInternalFunction($statements_analyzer, $function_call_info, $code_location, $context);

        if ($function_name instanceof PhpParser\Node\Name && $function_call_info->function_id) {
            NamedFunctionCallHandler::handle(
                $statements_analyzer,
                $codebase,
                $stmt,
                $real_stmt,
                $function_name,
                strtolower($function_call_info->function_id),
                $context,
            );

            // the handler gives the calls of some functions their type
            if ($other_callees_type !== null) {
                $statements_analyzer->node_data->setType(
                    $real_stmt,
                    Type::combineUnionTypes(
                        $statements_analyzer->node_data->getType($real_stmt),
                        $other_callees_type,
                        $codebase,
                    ),
                );
            }
        }

        if (!$statements_analyzer->node_data->getType($real_stmt)) {
            $statements_analyzer->node_data->setType($real_stmt, Type::getMixed());
        }

        return true;
    }

    /**
     * The assertions on the arguments of a call that hold when it returns true, or when it returns false
     *
     * @param array<int, Possibilities> $assertions
     * @return list<Possibilities>
     */
    private static function getConditionalAssertions(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $stmt,
        FunctionLikeStorage $function_storage,
        array $assertions,
        TemplateResult $template_result,
    ): array {
        return array_map(
            static fn(Possibilities $assertion): Possibilities =>
                $assertion->getUntemplatedCopy($template_result, null, $statements_analyzer->codebase),
            self::getAssertionsOnArgs(
                self::markUnknownClasses($assertions, $template_result, $stmt, $function_storage),
                $function_storage,
                $stmt->getArgs(),
                $statements_analyzer->node_data,
                $context->strict_types,
                $context,
                $statements_analyzer->codebase,
            ),
        );
    }

    /**
     * A call of a closure the analysis doesn't know the target of, e.g. of one a function-like returned, gives what
     * the closure holds: what the closures it may be return (see ClosureAnalyzer::analyzeExpression()). Other callable
     * values hold more than what calling them gives, as the object of a callable array.
     *
     * @param list<non-empty-lowercase-string> $callable_ids the callables the callee may be that are known. The
     *                                                       closure of a method may hold more too: its object.
     */
    private static function taintCallOfUnknownCallable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr $real_stmt,
        array $callable_ids,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null || !$stmt->name instanceof PhpParser\Node\Expr) {
            return;
        }

        $callable_type = $statements_analyzer->node_data->getType($stmt->name);
        $stmt_type = $statements_analyzer->node_data->getType($real_stmt);

        if ($callable_type === null
            || $stmt_type === null
            || $callable_type->parent_nodes === []
            || !array_all(
                $callable_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TClosure,
            )
            || ($callable_ids !== [] && !FunctionCallReturnTypeFetcher::mayBeUnknownCallable($callable_type))
            || array_any(
                $callable_ids,
                static fn(string $callable_id): bool => FunctionCallReturnTypeFetcher::isMethodHeldWithItsObject(
                    $statements_analyzer,
                    $callable_id,
                ),
            )
        ) {
            return;
        }

        $result_node = DataFlowNode::getForAssignment(
            DataFlowNode::CLOSURE_RESULT,
            new CodeLocation($statements_analyzer, $stmt),
        );
        $graph->addNode($result_node);
        // the call already uses the variable the closure is in
        $statements_analyzer->variable_use_graph?->addTaintOnlySource($result_node);

        foreach ($callable_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $result_node, '=');
        }

        $statements_analyzer->node_data->setType(
            $real_stmt,
            $stmt_type->addParentNodes([$result_node->id => $result_node]),
        );
    }

    /**
     * Forgets the memoized results of methods the callable values a call ran may have changed: of any object when they
     * may write properties, of `$this` when they may write those of the caller's `$this`. Without remembered property
     * assignments, the properties themselves too, as after a call of a named function.
     *
     * @param CapabilitySet $capabilities
     * @param array<string, true> $kept_memoized_results memoized results the callables cannot change
     */
    public static function forgetWhatCallablesMayWrite(
        Context $context,
        Config $config,
        int $capabilities,
        array $kept_memoized_results,
    ): void {
        $methods_only = $config->remember_property_assignments_after_call || $context->collect_initializations;

        $context->removeMutableObjectVars(
            $methods_only,
            $capabilities & ~Capabilities::WRITE_THIS_PROPS,
            $kept_memoized_results,
        );

        if (($capabilities & Capabilities::WRITE_THIS_PROPS) !== 0) {
            $context->removeMutableObjectVars(
                $methods_only,
                Capabilities::WRITE_THIS_PROPS,
                $kept_memoized_results,
                '$this',
            );
        }
    }

    /**
     * The method a callable array `[$this, 'method']` written out in the call names
     *
     * @psalm-capabilities read-props
     */
    private static function getMethodOfThisCalled(PhpParser\Node\Name|PhpParser\Node\Expr $function_name): ?string
    {
        if (!$function_name instanceof PhpParser\Node\Expr\Array_ || count($function_name->items) !== 2) {
            return null;
        }

        [$object, $method] = $function_name->items;

        return $object->key === null
            && $method->key === null
            && !$object->unpack
            && !$method->unpack
            && $object->value instanceof PhpParser\Node\Expr\Variable
            && $object->value->name === 'this'
            && $method->value instanceof PhpParser\Node\Scalar\String_
                ? $method->value->value
                : null;
    }

    /**
     * The capabilities a callable array `[$object, $method]` whose method isn't known requires: any method of the
     * object may run, `__call()` too, which only the class contract of each part of its type caps (see
     * MethodCallPurityAnalyzer::getClassContractCapabilities()). A method writing the object's own properties writes
     * those of the receiver: the caller's `$this` or another object, unless the callable is written out in the call
     * (`[$this, $method]()`). Any other callable may do anything.
     *
     * @return CapabilitySet
     */
    private static function getCallableArrayContractCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        Atomic $callable,
        PhpParser\Node\Expr $function_name,
    ): int {
        if (!$callable instanceof TKeyedArray
            || !isset($callable->properties[0])
            || count($callable->properties) !== 2
        ) {
            return Capabilities::ALL;
        }

        $capabilities = Capabilities::NONE;

        foreach ($callable->properties[0]->getAtomicTypes() as $object_type) {
            $capabilities |= MethodCallPurityAnalyzer::getClassContractCapabilities($codebase, $object_type);
        }

        return self::getCallableArrayReceiverCapabilities(
            $statements_analyzer,
            $context,
            $callable,
            $function_name,
            $capabilities,
        );
    }

    /**
     * The capabilities calling a method that may use $capabilities through the callable array `[$object, $method]`
     * requires, given its object: what the method writes of its own object it writes of the caller's `$this` only
     * when the object is that `$this` (see MethodCallPurityAnalyzer::getReceiverCallCapabilities()). Of another
     * callable (`'C::m'`), the method has no object.
     *
     * @param CapabilitySet $capabilities
     * @return CapabilitySet
     * @psalm-capabilities read-props
     */
    private static function getCallableArrayReceiverCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Atomic $callable,
        PhpParser\Node\Expr $function_name,
        int $capabilities,
    ): int {
        if ($capabilities === Capabilities::ALL
            || !$callable instanceof TKeyedArray
            || !isset($callable->properties[0])
            || count($callable->properties) !== 2
        ) {
            return $capabilities;
        }

        $receiver = $function_name instanceof PhpParser\Node\Expr\Array_
            && count($function_name->items) === 2
            && isset($function_name->items[0])
            && !$function_name->items[0]->unpack
            ? $function_name->items[0]->value
            : null;

        if ($receiver !== null) {
            return MethodCallPurityAnalyzer::getReceiverCallCapabilities(
                $statements_analyzer,
                $receiver,
                $capabilities,
            );
        }

        // the receiver may be the caller's `$this`, if it has one, as well as another object
        return MethodCallPurityAnalyzer::getCapabilitiesForReceiver(
            $capabilities & ~Capabilities::READ_PROPS,
            false,
            $callable->properties[0]->from_global_state,
        ) | (isset($context->vars_in_scope['$this']) ? $capabilities & Capabilities::WRITE_THIS_PROPS : 0);
    }

    /**
     * Follows the taints of a call of callable arrays and `Class::method` strings through the methods they name, as
     * those of the calls of the methods: what is wrong with these isn't reported, the callable was checked already
     *
     * @param Context|null $context_before_arguments given when one of the methods left its values in $context already
     */
    private static function taintCallableMethods(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr\FuncCall $real_stmt,
        PhpParser\Node\Expr $function_name,
        FunctionCallInfo $function_call_info,
        ?Context $context_before_arguments,
    ): void {
        if ($function_call_info->callable_methods === []
            || $statements_analyzer->getTaintFlowGraphWithSuppressed() === null
            || $context->collect_initializations
        ) {
            return;
        }

        // only one of the callables runs: none sees what another leaves in the variables
        $original_context = $context_before_arguments ?? clone $context;
        $contexts_after_call = [];

        // a callable that isn't one of the methods may leave the variables as they were
        if ($function_call_info->has_unknown_callee || $function_call_info->arguments_counted) {
            $contexts_after_call[] = $original_context;
        }

        foreach ($function_call_info->callable_methods as [$method_id, $object_type]) {
            // `\::method` names no class
            if ($method_id->fq_class_name === '') {
                continue;
            }

            // no identifier holds the empty name __call() may be given
            $name = $method_id->method_name === ''
                ? new VirtualString('', $function_name->getAttributes())
                : new VirtualIdentifier($method_id->method_name, $function_name->getAttributes());

            if ($object_type?->hasObjectType() === true) {
                $object = $function_name instanceof PhpParser\Node\Expr\Array_
                    && isset($function_name->items[0])
                    && !$function_name->items[0]->unpack
                    ? $function_name->items[0]->value
                    : new VirtualPipeValue($object_type, $function_name->getAttributes());

                $call = new VirtualMethodCall($object, $name, $stmt->getArgs(), $stmt->getAttributes());
            } else {
                $call = new VirtualStaticCall(
                    new VirtualFullyQualified($method_id->fq_class_name, $function_name->getAttributes()),
                    $name,
                    $stmt->getArgs(),
                    $stmt->getAttributes(),
                );
            }

            $call_context = clone $original_context;
            $parent_nodes = self::getTypeOfTrialCall($statements_analyzer, $call_context, $call)->parent_nodes ?? [];

            if ($parent_nodes !== []) {
                $statements_analyzer->node_data->setType(
                    $real_stmt,
                    ($statements_analyzer->node_data->getType($real_stmt) ?? Type::getMixed())
                        ->addParentNodes($parent_nodes),
                );
            }

            $contexts_after_call[] = $call_context;
        }

        // the variables passed by reference and the object hold what any of the methods leaves in them
        foreach ($contexts_after_call as $call_context) {
            foreach ($call_context->vars_in_scope as $var_id => $type) {
                if (isset($context->vars_in_scope[$var_id]) && $context->vars_in_scope[$var_id] !== $type) {
                    $context->vars_in_scope[$var_id] = $context->vars_in_scope[$var_id]
                        ->addParentNodes($type->parent_nodes);
                }
            }
        }
    }

    /**
     * The type of a call one of the callables of a call gives, from a trial analysis that leaves the node types and the
     * issues alone
     */
    private static function getTypeOfTrialCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $call,
    ): ?Union {
        $statements_analyzer->node_data->startTrial();
        $edits_before = IssueBuffer::startDiscardedRecording();

        // the arguments are counted by the analysis of the real call
        $analyzer = $statements_analyzer->codebase->analyzer;
        $file_path = $statements_analyzer->getFilePath();
        $original_mixed_counts = $analyzer->getMixedCountsForFile($file_path);

        try {
            ExpressionAnalyzer::analyze($statements_analyzer, $call, $context);

            return $statements_analyzer->node_data->getType($call);
        } finally {
            $analyzer->setMixedCountsForFile($file_path, $original_mixed_counts);
            IssueBuffer::stopDiscardedRecording($edits_before);
            $statements_analyzer->node_data->rollbackTrial();
        }
    }

    /**
     * Adds what the functions named by a union return for the arguments of the call to $type, what its other callables
     * return, except the last function: the call is analysed as a call of it
     */
    private static function addTypeOfOtherFunctions(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $stmt,
        FunctionCallInfo $function_call_info,
        ?Union $type,
    ): ?Union {
        $union_receiver_assertions = UnionReceiverAssertions::forArguments($stmt->getArgs(), $context);

        foreach (array_slice($function_call_info->function_names, 0, -1) as $function_name) {
            // their taints are still followed, and each types the closures it is given
            if ($type?->isMixed()
                && $statements_analyzer->getTaintFlowGraphWithSuppressed() === null
                && $union_receiver_assertions === null
            ) {
                break;
            }

            $union_receiver_assertions?->startTrialCallee();

            try {
                $type = Type::combineUnionTypes(
                    self::getTypeOfTrialCall(
                        $statements_analyzer,
                        clone $context,
                        new VirtualFuncCall($function_name, $stmt->getArgs(), $stmt->getAttributes()),
                    ) ?? Type::getMixed(),
                    $type,
                    $statements_analyzer->codebase,
                );
            } finally {
                $union_receiver_assertions?->endTrialCallee();
            }
        }

        return $type;
    }

    /**
     * What the method a callable array or `Class::method` string names returns, null when it isn't known
     */
    private static function getCallableMethodReturnType(Codebase $codebase, TCallable|TClosure $callable): ?Union
    {
        $return_type = $callable->return_type;

        if ($return_type === null) {
            return null;
        }

        // the arguments aren't matched with the method's own templates here: they give their bounds
        $collector = new TemplateTypeCollector();
        $collector->traverse($return_type);

        $method_template_bounds = [];

        foreach ($collector->getTemplateTypes() as $template) {
            if (str_starts_with($template->defining_class, 'fn-')) {
                $method_template_bounds[$template->param_name][$template->defining_class] = $template->as;
            }
        }

        return $method_template_bounds === []
            ? $return_type
            : TemplateInferredTypeReplacer::replace(
                $return_type,
                new TemplateResult([], $method_template_bounds),
                $codebase,
            );
    }

    /**
     * @return list<FunctionLikeParameter>|null
     */
    private static function getParamsFromCallMap(Codebase $codebase, ?MethodIdentifier $method_id): ?array
    {
        return $method_id !== null
            && $codebase->classlike_storage_provider->has($method_id->fq_class_name)
            && InternalCallMapHandler::inCallMap((string) $method_id)
            ? $codebase->methods->getMethodParams($method_id)
            : null;
    }

    /**
     * Whether the caller can't access the method, so PHP runs `__call()` or `__callStatic()` of its class instead
     */
    private static function isHiddenByMagicCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        MethodIdentifier $method_id,
    ): bool {
        $method_ids = $statements_analyzer->codebase->classlike_storage_provider
            ->get($method_id->fq_class_name)
            ->declaring_method_ids;

        return (isset($method_ids['__call']) || isset($method_ids['__callstatic']))
            && !MethodAnalyzer::isMethodVisible($method_id, $context, $statements_analyzer);
    }

    /**
     * Analyses and checks the arguments of a call through a callable array or `Class::method` string as those of a
     * call of the method it names
     *
     * @param list<PhpParser\Node\Arg> $args
     * @param Union|null $receiver_type the object or class of the callable array, null for a string
     */
    private static function checkCallableMethodArgs(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
        CodeLocation $code_location,
        MethodIdentifier $method_id,
        ?Union $receiver_type,
    ): bool {
        $codebase = $statements_analyzer->codebase;
        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
        $method_storage = $declaring_method_id !== null && $codebase->methods->hasStorage($declaring_method_id)
            ? $codebase->methods->getStorage($declaring_method_id)
            : null;

        $receiver = $receiver_type?->isSingleAtomic() === true ? $receiver_type->getSingleAtomic() : null;
        $names_class = $receiver_type === null
            || $receiver instanceof TLiteralString;

        // the member of an intersection the method is of, and the others, which may declare it too
        $object = null;
        $siblings = [];

        foreach (self::getMembersOfReceiver($receiver) as $member) {
            if ($object === null
                && $member instanceof TNamedObject
                && strtolower($member->value) === strtolower($method_id->fq_class_name)
            ) {
                $object = $member;
            } else {
                $siblings[] = $member;
            }
        }

        // as for a direct `C::m()`, a `@method static` wins over the static method it redeclares
        if ($object === null
            && $method_storage?->is_static === true
            && isset($class_storage->pseudo_static_methods[$method_id->method_name])
            && $codebase->methods->pseudoMethodWinsOverMethod($method_id, true)
        ) {
            $method_storage = null;
        }

        // a `@method` has no method storage: its own, and the class whose docblock declares it, stand for them
        $pseudo = $method_storage === null
            ? self::findPseudoMethod($codebase, $class_storage, $method_id, $object !== null)
            : null;

        $class_template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $pseudo[1]
                ?? ($declaring_method_id !== null && $method_storage !== null
                    ? $codebase->methods->getClassLikeStorageForMethod($declaring_method_id)
                    : $class_storage),
            $class_storage,
            $method_id->method_name,
            $object ?? new TNamedObject($method_id->fq_class_name),
        ) ?? [];

        $template_result = new TemplateResult([], $class_template_params);
        $template_result->receiver_bindings = $class_template_params;

        $static_receiver = null;

        if ($names_class) {
            $template_result->static_class_type = $method_id->fq_class_name;
            $template_result->static_class_is_final = true;
        } elseif ($object !== null && $object === $receiver && $siblings === []) {
            // a static method has no instance: its `static` is the class of the receiver, as for the return type
            $static_receiver = ($method_storage ?? $pseudo[0] ?? null)?->is_static === true
                ? MethodCallReturnTypeFetcher::getStaticMethodReceiver($object)
                : $object;
        }

        $overload = self::prepareMethodCallArgs(
            $statements_analyzer,
            $codebase,
            $context,
            $method_id,
            $class_storage,
            $method_storage,
            $template_result,
            $class_template_params,
            $object,
            $static_receiver,
            $args,
        );

        // the call picks the signature of a `@method` declared several times, as a direct call does
        if ($pseudo !== null) {
            $overload = MissingMethodCallHandler::selectOverload(
                $statements_analyzer,
                $codebase,
                $args,
                $context,
                $pseudo[2],
                $pseudo[0],
            );
        }

        $intersection_method_ids = AtomicMethodCallAnalyzer::getIntersectionMethodIds($codebase, $method_id, $siblings);

        if (!self::checkMethodArgs(
            $method_id,
            $args,
            $template_result,
            $context,
            $code_location,
            $statements_analyzer,
            $names_class && $method_storage?->is_static === true,
            $overload,
            $intersection_method_ids,
        )) {
            return false;
        }

        // checkMethodArgs() counts the arguments of static and native methods and constructors only
        if ($method_storage !== null
            && !$method_storage->is_static
            && $method_id->method_name !== '__construct'
            && !InternalCallMapHandler::inCallMap((string) $declaring_method_id)
            && !array_any(
                [
                    $method_storage,
                    ...array_map($codebase->methods->getStorage(...), $intersection_method_ids),
                ],
                static fn(MethodStorage $storage): bool => ExistingAtomicMethodCallAnalyzer::takesArgCount(
                    $storage,
                    $args,
                ),
            )
        ) {
            IssueBuffer::maybeAdd(
                new TooManyArguments(
                    'Too many arguments for method ' . (string) $declaring_method_id . ' - saw ' . count($args),
                    $code_location,
                    (string) $declaring_method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        return true;
    }

    /**
     * The `@method` a call through a callable names: its storage, the class whose docblock declares it and the
     * overloads it has there (as for a direct call)
     *
     * @return array{MethodStorage, ClassLikeStorage, non-empty-list<MethodStorage>|null}|null
     * @psalm-capabilities read-props
     */
    private static function findPseudoMethod(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        MethodIdentifier $method_id,
        bool $on_object,
    ): ?array {
        $name = $method_id->method_name;
        $static = $class_storage->pseudo_static_methods[$name] ?? null;

        // a call on a class takes the `@method static` when there is also a non-static one, a call on an object doesn't
        $found = $on_object || $static === null
            ? MissingMethodCallHandler::findPseudoMethodAndClassStorages($codebase, $class_storage, $name)
            : null;

        if ($found !== null) {
            return [$found[0], $found[1], $found[1]->pseudo_method_overloads[$name] ?? null];
        }

        if ($static === null) {
            return null;
        }

        $declaring = AtomicStaticCallAnalyzer::getDeclaringPseudoStaticStorage($codebase, $class_storage, $name);

        return [$static, $declaring, $declaring->pseudo_static_method_overloads[$name] ?? null];
    }

    /**
     * The types an object is an intersection of, those of the bound for a template
     *
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getMembersOfReceiver(?Atomic $receiver): array
    {
        if ($receiver instanceof TTemplateParam) {
            return [
                ...($receiver->as->isSingleAtomic()
                    ? self::getMembersOfReceiver($receiver->as->getSingleAtomic())
                    : []),
                ...array_values($receiver->extra_types),
            ];
        }

        return $receiver instanceof TNamedObject
            ? [$receiver, ...array_values($receiver->getIntersectionTypes())]
            : [];
    }

    /**
     * What a callable the call may be returns is part of the type of the call, or all of it when it has none yet;
     * a callable whose return type is unknown (null) makes the call mixed
     */
    private static function addToTypeOfCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $real_stmt,
        ?Union $return_type,
    ): void {
        $stmt_type = $statements_analyzer->node_data->getType($real_stmt);

        if ($return_type === null || $stmt_type?->isMixed()) {
            $statements_analyzer->node_data->setType($real_stmt, Type::getMixed());

            return;
        }

        $statements_analyzer->node_data->setType(
            $real_stmt,
            $stmt_type ? Type::combineUnionTypes($stmt_type, $return_type) : $return_type,
        );
    }

    /**
     * Charges the call of callable string or array $var_type_part what the method it names requires (see
     * getIntersectionCallableArrayMethods() for one on an intersection), or, if it names none (and isn't the name of
     * a function, see FunctionCallInfo::$new_function_name), what the class contract of its object allows, and gives
     * the call the return type of the method
     */
    private static function signalCallableArrayCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr $function_name,
        Atomic $var_type_part,
        ?MethodIdentifier $potential_method_id,
        FunctionCallInfo $function_call_info,
        PhpParser\Node\Expr\FuncCall $real_stmt,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $has_new_function_name = $function_call_info->new_function_name !== null;
        $called_capabilities = Capabilities::NONE;

        // a literal string names a function, whose params and type are those of the call
        if ($potential_method_id || !$var_type_part instanceof TLiteralString) {
            $callable = $potential_method_id
                ? CallableTypeComparator::getCallableFromAtomic(
                    $codebase,
                    $var_type_part,
                    null,
                    $statements_analyzer,
                    $context,
                )
                : null;

            self::addToTypeOfCall(
                $statements_analyzer,
                $real_stmt,
                $callable !== null ? self::getCallableMethodReturnType($codebase, $callable) : null,
            );

            // the callmap alone declares a method of a class whose extension isn't loaded
            $params = $callable !== null
                ? $callable->params
                : self::getParamsFromCallMap($codebase, $potential_method_id);

            if ($potential_method_id !== null && ($callable !== null || $params !== null)) {
                if ($function_call_info->has_callable
                    || $params === null
                    || self::isHiddenByMagicCall($statements_analyzer, $context, $potential_method_id)
                ) {
                    $function_call_info->other_callees_params[] = $params;
                } else {
                    $function_call_info->function_params = $params;
                    $function_call_info->has_callable = true;
                    $function_call_info->checked_method = [
                        $potential_method_id,
                        $var_type_part instanceof TKeyedArray ? $var_type_part->properties[0] ?? null : null,
                    ];
                }
            } else {
                $function_call_info->has_unknown_callee = true;
            }
        }

        if ($potential_method_id && $codebase->methods->hasStorage($potential_method_id)) {
            $potential_method_storage = $codebase->methods->getStorage($potential_method_id);

            $capabilities = self::getCallableArrayReceiverCapabilities(
                $statements_analyzer,
                $context,
                $var_type_part,
                $function_name,
                $potential_method_storage->capabilities,
            );
            $called_capabilities = $capabilities;

            $function_call_info->addCallable(
                $capabilities,
                MethodCallPurityAnalyzer::getMemoizedResultsKeptByCallableCall(
                    $context,
                    $codebase,
                    $var_type_part,
                    $function_name,
                    $potential_method_storage,
                ),
            );

            $statements_analyzer->signalMutation(
                $capabilities,
                $context,
                'method ' . (string) $potential_method_id,
                ImpureMethodCall::class,
                $stmt,
                null,
                false,
                $potential_method_storage,
            );
        } elseif (!$has_new_function_name
            && ($intersection_method_storages = self::getIntersectionCallableArrayMethods(
                $codebase,
                $var_type_part,
            )) !== []
        ) {
            // a method of another part of an intersection
            foreach ($intersection_method_storages as $intersection_method_storage) {
                $capabilities = self::getCallableArrayReceiverCapabilities(
                    $statements_analyzer,
                    $context,
                    $var_type_part,
                    $function_name,
                    $intersection_method_storage->capabilities,
                );

                $function_call_info->addCallable($capabilities);
                $called_capabilities |= $capabilities;

                $statements_analyzer->signalMutation(
                    $capabilities,
                    $context,
                    'method ' . $intersection_method_storage->defining_fqcln . '::'
                        . (string) $intersection_method_storage->cased_name,
                    ImpureMethodCall::class,
                    $stmt,
                    null,
                    false,
                    $intersection_method_storage,
                );
            }
        } elseif (!$has_new_function_name) {
            // a callable string or array whose target is unknown may do anything, but a method of an
            // object whose class contract caps them all
            $capabilities = ByRefArgumentAnalyzer::adjustUnknownParamsCapabilities(
                $statements_analyzer,
                $context,
                self::getCallableArrayContractCapabilities(
                    $statements_analyzer,
                    $codebase,
                    $context,
                    $var_type_part,
                    $function_name,
                ),
                $stmt->isFirstClassCallable() ? [] : $stmt->getArgs(),
            );

            $function_call_info->addCallable($capabilities);

            $statements_analyzer->signalMutation(
                $capabilities,
                $context,
                'function call on ' . $var_type_part->getId(),
                ImpureFunctionCall::class,
                $stmt,
            );
        }

        if (!$stmt->isFirstClassCallable() && ($called_capabilities & Capabilities::READ_GLOBALS) !== 0) {
            $real_stmt->setAttribute(GlobalStateAnalyzer::ATTRIBUTE, true);
        }
    }

    /**
     * What a call of the closure returns: what its body returns is inferred from the variables it captured by
     * reference as they were once it was created, and holds only while they still are
     *
     * @psalm-capabilities read-props
     */
    private static function getReturnTypeOfClosureCall(Context $context, TClosure|TCallable $closure): ?Union
    {
        return $closure instanceof TClosure
            && $closure->body_return_type !== null
            && ClosureAnalyzer::holdsCreationTypes($context->vars_in_scope, $closure)
                ? $closure->body_return_type
                : $closure->return_type;
    }

    /**
     * The methods a callable array `[$object, 'method']` may call when the class of its object doesn't have the
     * method, but the object is an intersection: the method of each other part that has it.
     *
     * @return list<MethodStorage>
     * @psalm-capabilities read-props
     */
    private static function getIntersectionCallableArrayMethods(Codebase $codebase, Atomic $callable): array
    {
        if (!$callable instanceof TKeyedArray
            || !isset($callable->properties[0], $callable->properties[1])
            || !$callable->properties[0]->isSingleAtomic()
            || !$callable->properties[1]->isSingleStringLiteral()
        ) {
            return [];
        }

        $object_type = $callable->properties[0]->getSingleAtomic();

        if (!$object_type instanceof TNamedObject) {
            return [];
        }

        $method_name_lc = strtolower($callable->properties[1]->getSingleStringLiteral()->value);

        $method_storages = [];

        foreach ($object_type->getIntersectionTypes() as $intersection_type) {
            if (!$intersection_type instanceof TNamedObject) {
                continue;
            }

            $method_id = $codebase->methods->getDeclaringMethodId(
                new MethodIdentifier($intersection_type->value, $method_name_lc),
            );

            if ($method_id !== null && $codebase->methods->hasStorage($method_id)) {
                $method_storages[] = $codebase->methods->getStorage($method_id);
            }
        }

        return $method_storages;
    }

    /**
     * Resolves the function the call names, in $function_call_info, which keeps what the other callables of a union do
     */
    private static function handleNamedFunction(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr\FuncCall $real_stmt,
        PhpParser\Node\Name $function_name,
        Context $context,
        CodeLocation $code_location,
        FunctionCallInfo $function_call_info,
    ): void {
        $is_first_class_callable = $stmt->isFirstClassCallable();
        $args = $is_first_class_callable ? [] : $stmt->getArgs();

        $codebase = $statements_analyzer->codebase;
        $codebase_functions = $codebase->functions;

        $original_function_id = $function_name->toString();

        if (!$function_name instanceof PhpParser\Node\Name\FullyQualified) {
            $function_call_info->function_id = $codebase_functions->getFullyQualifiedFunctionNameFromString(
                $original_function_id,
                $statements_analyzer,
            );
        } else {
            $function_call_info->function_id = $original_function_id;
        }

        $namespaced_function_exists = $codebase_functions->functionExists(
            $statements_analyzer,
            strtolower($function_call_info->function_id),
        );

        $can_be_global_function = Functions::canBeGlobalFunction($function_name, $statements_analyzer);

        if (!$namespaced_function_exists && $can_be_global_function) {
            $function_call_info->in_call_map = InternalCallMapHandler::inCallMap($original_function_id);
            $function_call_info->is_stubbed = $codebase_functions->hasStubbedFunction($original_function_id);

            if ($function_call_info->is_stubbed || $function_call_info->in_call_map) {
                $function_call_info->function_id = $original_function_id;
            }
        } else {
            $function_call_info->in_call_map = InternalCallMapHandler::inCallMap($function_call_info->function_id);
            $function_call_info->is_stubbed = $codebase_functions->hasStubbedFunction($function_call_info->function_id);
        }

        $function_call_info->function_exists
            = $function_call_info->is_stubbed || $function_call_info->in_call_map || $namespaced_function_exists;

        if ($function_call_info->in_call_map || $function_call_info->is_stubbed) {
            ExtensionRequirementAnalyzer::check(
                $codebase,
                $function_call_info->function_id,
                false,
                new CodeLocation($statements_analyzer, $function_name),
                $context,
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if ($function_call_info->function_exists
            && !$is_first_class_callable
            && $codebase->store_node_types
            && !$context->collect_initializations
        ) {
            ArgumentMapPopulator::recordArgumentPositions(
                $statements_analyzer,
                // the written arguments
                $stmt->name === $real_stmt->name ? $real_stmt : $stmt,
                $codebase,
                $function_call_info->function_id,
            );
        }

        $is_predefined = true;

        if (!$function_call_info->in_call_map) {
            $predefined_functions = $codebase->config->getPredefinedFunctions();
            $is_predefined = isset($predefined_functions[strtolower($original_function_id)])
                || isset($predefined_functions[strtolower($function_call_info->function_id)]);

            $function_is_missing = $context->check_functions
                ? self::checkFunctionExists(
                    $statements_analyzer,
                    $function_call_info->function_id,
                    $code_location,
                    $can_be_global_function,
                    $context,
                ) === false
                : !$function_call_info->function_exists;

            if ($function_is_missing) {
                if ($args !== []) {
                    ArgumentsAnalyzer::analyze(
                        $statements_analyzer,
                        $args,
                        null,
                        null,
                        $context,
                    );
                }

                return;
            }
        }

        $function_call_info->function_exists = true;

        $dynamic_function_storage = null;

        if ($codebase->functions->dynamic_storage_provider->has($function_call_info->function_id)) {
            $dynamic_function_storage = $codebase->functions->dynamic_storage_provider->getFunctionStorage(
                $stmt,
                $statements_analyzer,
                $function_call_info->function_id,
                $context,
                $code_location,
            );
        }

        if ($dynamic_function_storage) {
            $function_call_info->function_storage = $dynamic_function_storage;
            $function_call_info->function_params = $dynamic_function_storage->params;
            $function_call_info->defined_constants = $dynamic_function_storage->defined_constants;
        } elseif (!$function_call_info->in_call_map || $function_call_info->is_stubbed) {
            try {
                $function_call_info->function_storage = $codebase_functions->getStorage(
                    $statements_analyzer,
                    strtolower($function_call_info->function_id),
                );
                $function_storage = $function_call_info->function_storage;

                if ($function_storage->overloads !== [] && !$is_first_class_callable) {
                    // when no overload accepts the arguments but the real signature does, the call is the real one
                    $selected_overload = OverloadSelector::selectOrReal(
                        $statements_analyzer,
                        $codebase,
                        $args,
                        $context,
                        $function_storage->overloads,
                        $function_storage,
                    );

                    if ($selected_overload !== null) {
                        $function_call_info->function_storage = $function_storage->withOverload($selected_overload);
                        $function_storage = $function_call_info->function_storage;
                    }
                }

                $function_call_info->function_params = $function_call_info->function_storage->params;

                if ($function_call_info->in_call_map && $function_storage->cased_name !== null) {
                    // a function imported with an alias is called by the alias: its name is the imported one
                    $imported_name = $function_name->isUnqualified()
                        ? $statements_analyzer->getAliases()->functions[strtolower($function_name->getFirst())]
                            ?? null
                        : null;

                    CallAnalyzer::checkFunctionNameCase(
                        $statements_analyzer,
                        $function_storage,
                        $imported_name ?? $function_name->getLast(),
                        $code_location,
                        $function_call_info->function_id,
                    );
                }

                if (!$is_predefined) {
                    $function_call_info->defined_constants = $function_storage->defined_constants;
                }
            } catch (UnexpectedValueException) {
                $function_call_info->function_params = [
                    new FunctionLikeParameter('args', false, null, null, null, null, false, false, true),
                ];
            }
        } else {
            $function_callable = InternalCallMapHandler::getCallableFromCallMapById(
                $codebase,
                $function_call_info->function_id,
                $args,
                $statements_analyzer->node_data,
            );

            $function_call_info->function_params = $function_callable->params;
        }

        if ($codebase->functions->params_provider->has($function_call_info->function_id)) {
            $provided_params = $codebase->functions->params_provider->getFunctionParams(
                $statements_analyzer,
                $function_call_info->function_id,
                $args,
                $context,
                $code_location,
            );

            if ($provided_params !== null) {
                $function_call_info->function_params = $provided_params;
                $function_call_info->function_params_from_provider = true;
            }
        }

        if ($codebase->store_node_types
            && !$context->collect_initializations
        ) {
            $codebase->analyzer->addNodeReference(
                $statements_analyzer->getFilePath(),
                $function_name,
                $function_call_info->function_id . '()',
            );
        }
    }

    /**
     * The signature of the generic function or method a first-class callable was made from, when the closure called
     * is that callable as it was made, with the templates of the function or method standing for their bounds: the
     * call infers them from its arguments, as a call of the function or method does. A closure whose type changed
     * since it was made has no such signature.
     *
     * @return array{list<FunctionLikeParameter>, Union, array<string, non-empty-array<string, Union>>}|null
     */
    private static function getGenericCallableSignature(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ?Union $callee_type,
    ): ?array {
        $closure = $callee_type !== null && $callee_type->isSingleAtomic() ? $callee_type->getSingleAtomic() : null;

        // a first-class callable of a generic function keeps its templates: it is called as a generic callable is
        if (!$closure instanceof TClosure
            || $closure->templates !== null
            || $closure->callable_id === null
            || $closure->params === null
            || $closure->return_type === null
        ) {
            return null;
        }

        $signatures = str_contains($closure->callable_id, '::')
            ? self::getMethodCallableSignatures($statements_analyzer, $closure->callable_id, $closure)
            : self::getFunctionCallableSignatures($statements_analyzer, $context, $closure->callable_id);

        $closure_id = self::getConstructionSiteId($statements_analyzer->codebase, $closure);

        foreach ($signatures as [$erased, $generic, $template_types]) {
            if (self::getConstructionSiteId($statements_analyzer->codebase, $erased) === $closure_id
                && $generic->params !== null
                && $generic->return_type !== null
            ) {
                return [$generic->params, $generic->return_type, $template_types];
            }
        }

        return null;
    }

    /**
     * The types a part of the type of a callee is called as, before and after the other parts: those a template
     * stands for, the arrays of each method a callable array may name, the callable arrays a shape may be, the generic
     * callable of an object of that type, which infers its templates, the member an object shape or an iterable is
     * called as. Null if it is called as it is.
     *
     * @return array{list<Atomic>, list<Atomic>}|null
     */
    private static function getCalledTypesOf(StatementsAnalyzer $statements_analyzer, Atomic $type): ?array
    {
        if ($type instanceof TTemplateParam
            || $type instanceof TTemplateKeyOf
            || $type instanceof TTemplateValueOf
            || TemplateKeyOrValueOf::isOfPropertiesOfATemplate($type)
        ) {
            return [[], self::getTemplateCalledTypes($statements_analyzer, $type)];
        }

        if ($type instanceof TKeyedArray) {
            $callable_arrays = count($type->properties) === 2
                ? self::splitCallableArrayByMethodName($type)
                : (CallableTypeComparator::getPossibleCallableArrays($statements_analyzer->codebase, $type) ?: null);

            return $callable_arrays === null ? null : [$callable_arrays, []];
        }

        if ($type instanceof TObjectWithProperties || $type instanceof TIterable) {
            $member = CallableTypeComparator::getCalledMember($statements_analyzer->codebase, $type);

            return $member === null ? null : [[$member], []];
        }

        $callable = $type instanceof TClosure || $type instanceof TCallable ? null : self::getGenericCallableOf($type);

        return $callable === null ? null : [[$callable], []];
    }

    /**
     * The generic callable a type is called as: itself, the bound of a template, the callable of an object of a
     * callable type, alone or in an intersection
     *
     * @psalm-pure
     */
    private static function getGenericCallableOf(?Atomic $type): TClosure|TCallable|null
    {
        while (!$type instanceof TClosure && !$type instanceof TCallable) {
            if ($type instanceof TTemplateParam) {
                $type = $type->as->isSingleAtomic() ? $type->as->getSingleAtomic() : null;
            } elseif ($type instanceof TCallableObject) {
                $type = $type->callable;
            } elseif ($type !== null && Type::isIntersectionType($type)) {
                $type = $type->getCallableMember();
            } else {
                return null;
            }
        }

        return $type->templates === null ? null : $type;
    }

    /**
     * The signature of a generic callable called (`$f` of type `Closure<T>(T): T`), with its templates named for
     * the call to infer them from its arguments, as for the call of a generic function
     *
     * @return array{
     *     list<FunctionLikeParameter>|null,
     *     ?Union,
     *     array<string, non-empty-array<string, Union>>,
     * }|null
     */
    private static function getCallableTemplateSignature(
        Codebase $codebase,
        ?Union $callee_type,
        FunctionCallInfo $function_call_info,
    ): ?array {
        // one of several callables is called with the templates at their bounds
        $callable = self::getGenericCallableOf(
            $callee_type?->isSingleAtomic() ? $callee_type->getSingleAtomic() : null,
        );

        if ($callable === null) {
            return null;
        }

        [$opened, $template_params, $defaults] = CallableTemplates::open(
            $codebase,
            $callable,
            CallableTemplates::OPEN_OWNER,
        );

        $template_types = [];

        foreach ($template_params as $offset => $template_param) {
            $template_types[$template_param->param_name][CallableTemplates::OPEN_OWNER] = $template_param->as;

            if ($defaults[$offset] ?? null) {
                $function_call_info->callable_template_defaults[$template_param->param_name]
                    [CallableTemplates::OPEN_OWNER] = $defaults[$offset];
            }
        }

        return [$opened->params, $opened->return_type, $template_types];
    }

    /**
     * @param non-empty-lowercase-string $function_id
     * @return list<array{TClosure, TClosure, non-empty-array<string, non-empty-array<string, Union>>}>
     */
    private static function getFunctionCallableSignatures(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $function_id,
    ): array {
        $codebase = $statements_analyzer->codebase;

        if (str_ends_with($function_id, ':-:closure')) {
            return [];
        }

        $storage = $codebase->functions->findStorage($statements_analyzer, $function_id);

        if ($storage === null) {
            return [];
        }

        $template_types = self::getInferableTemplateTypes($storage->template_types ?? []);

        [$generic, $template_types] = CallableTemplates::eraseLowerBounded(
            $codebase,
            new TClosure($storage->params, $storage->return_type),
            $template_types,
        );

        if ($template_types === []) {
            return [];
        }

        $callable = CallableTypeComparator::getCallableFromAtomic(
            $codebase,
            Type::getAtomicStringFromLiteral($function_id),
            null,
            $statements_analyzer,
            $context,
            true,
        );

        if (!$callable instanceof TCallable) {
            return [];
        }

        // the purity templates stand for their bounds, as in the type of the closure
        $purity_bounds = [];

        foreach ($storage->template_types ?? [] as $template_name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                if (Capabilities::isPurityType($bound)) {
                    $purity_bounds[$template_name][$defining_class] = $bound;
                }
            }
        }

        $generic = new TClosure($generic->params, $generic->return_type, $callable->purity);

        if ($purity_bounds !== []) {
            $generic = TemplateInferredTypeReplacer::replace(
                new Union([$generic]),
                new TemplateResult([], $purity_bounds),
                $codebase,
            )->getSingleAtomic();

            if (!$generic instanceof TClosure) {
                return [];
            }
        }

        return [[
            new TClosure($callable->params, $callable->return_type, $callable->purity),
            $generic,
            $template_types,
        ]];
    }

    /**
     * @param non-empty-lowercase-string $callable_id
     * @return list<array{TClosure, TClosure, non-empty-array<string, non-empty-array<string, Union>>}>
     */
    private static function getMethodCallableSignatures(
        StatementsAnalyzer $statements_analyzer,
        string $callable_id,
        TClosure $callee,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $method_id = MethodIdentifier::wrap($callable_id);

        if (!$codebase->methods->hasStorage($method_id)) {
            return [];
        }

        [$closure, $method_template_types] = MethodCallReturnTypeFetcher::getInheritedClosure(
            $codebase,
            $method_id,
            $codebase->methods->getStorage($method_id),
            $statements_analyzer,
        );
        [$closure, $method_template_types] = CallableTemplates::eraseLowerBounded(
            $codebase,
            $closure,
            $method_template_types,
        );

        $template_types = self::getInferableTemplateTypes($method_template_types);

        if ($template_types === []) {
            return [];
        }

        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);
        $signatures = [];
        $callee_id = self::getConstructionSiteId($codebase, $callee);

        // `static` is the class with its templates, which the object the method was called on bound
        $static_type_params = [];

        foreach ($class_storage->template_types ?? [] as $template_name => $bounds) {
            $static_type_params[] = new Union([
                new TTemplateParam($template_name, reset($bounds), array_key_first($bounds)),
            ]);
        }

        $static_type = $static_type_params !== []
            ? new TGenericObject($class_storage->name, $static_type_params)
            : $class_storage->name;

        // the first-class callable of an instance method expands generic types, that of a static method doesn't,
        // and `static` is the class itself when the method was called on an object that is no `static`
        $variants = [[true, $class_storage->final], [false, $class_storage->final]];

        if (!$class_storage->final) {
            $variants = [...$variants, [true, true], [false, true]];
        }

        foreach ($variants as [$expand_generic, $final]) {
            $erased = MethodCallReturnTypeFetcher::getFirstClassCallableType(
                $codebase,
                null,
                $closure,
                new TemplateResult([], []),
                $method_template_types,
                $class_storage->name,
                $static_type,
                $class_storage->parent_class,
                $final,
                $expand_generic,
            )->getSingleAtomic();

            if (!$erased instanceof TClosure) {
                continue;
            }

            if (self::getConstructionSiteId($codebase, $erased) === $callee_id) {
                $generic = TypeExpander::expandUnion(
                    $codebase,
                    TypeExpander::expandUnion($codebase, new Union([$closure]), null, null, null),
                    $class_storage->name,
                    $static_type,
                    $class_storage->parent_class,
                    true,
                    false,
                    $final,
                    $expand_generic,
                )->getSingleAtomic();

                // a template of the class the closure lost to mixed isn't bound by the call
                if ($generic instanceof TClosure
                    && self::hasTemplateTypes(
                        self::getClassTemplateTypes(new Union([$erased]), $method_template_types),
                        self::getClassTemplateTypes(new Union([$generic]), $method_template_types),
                    )
                ) {
                    $signatures[] = [$erased, $generic, $template_types];
                }

                continue;
            }

            // the templates of the class, bound by the object the method was called on, are read back from the
            // closure, and kept only when they make it again
            $class_bounds = self::inferClassTemplateBounds(
                $statements_analyzer,
                $erased,
                $callee,
                $method_template_types,
            );

            if ($class_bounds === null) {
                continue;
            }

            $bound_static_type = $static_type;

            if ($static_type_params !== []) {
                $bound_static_type_params = $static_type_params;

                foreach (array_keys($class_storage->template_types ?? []) as $i => $template_name) {
                    $bound = $class_bounds->lower_bounds[$template_name][$class_storage->name][0] ?? null;

                    if ($bound !== null && isset($bound_static_type_params[$i])) {
                        $bound_static_type_params[$i] = $bound->type;
                    }
                }

                $bound_static_type = new TGenericObject($class_storage->name, $bound_static_type_params);
            }

            $get_bound_closure = static fn(bool $keep_method_templates): Atomic
                => MethodCallReturnTypeFetcher::getFirstClassCallableType(
                    $codebase,
                    null,
                    $closure,
                    $class_bounds,
                    $method_template_types,
                    $class_storage->name,
                    $bound_static_type,
                    $class_storage->parent_class,
                    $final,
                    $expand_generic,
                    $keep_method_templates,
                )->getSingleAtomic();

            $bound_erased = $get_bound_closure(false);
            $bound_generic = $get_bound_closure(true);

            if ($bound_erased instanceof TClosure && $bound_generic instanceof TClosure) {
                $signatures[] = [
                    $bound_erased,
                    $bound_generic,
                    array_map(
                        static fn(array $bounds): array => array_map(
                            static fn(Union $bound): Union => TemplateInferredTypeReplacer::replace(
                                $bound,
                                $class_bounds,
                                $codebase,
                            ),
                            $bounds,
                        ),
                        $template_types,
                    ),
                ];
            }
        }

        return $signatures;
    }

    /**
     * The id of a closure with its type variables resolved as they were made: the id of one that was made earlier
     * holds the bounds its variables had then
     */
    private static function getConstructionSiteId(Codebase $codebase, TClosure $closure): string
    {
        $type = new Union([$closure]);
        (new TypeVariableResolver($codebase))->traverse($type);

        return $type->getId();
    }

    /**
     * The templates in a closure of a method other than the method's
     *
     * @param array<string, non-empty-array<string, Union>> $method_template_types
     * @return array<string, array<string, Union>>
     * @psalm-pure
     */
    private static function getClassTemplateTypes(Union $closure_type, array $method_template_types): array
    {
        $class_template_types = [];

        foreach ($closure_type->getTemplateTypes() as $template_type) {
            if (!isset($method_template_types[$template_type->param_name][$template_type->defining_class])) {
                $class_template_types[$template_type->param_name][$template_type->defining_class]
                    = $template_type->as;
            }
        }

        return $class_template_types;
    }

    /**
     * Whether every template in $other_template_types is in $template_types
     *
     * @param array<string, array<string, Union>> $template_types
     * @param array<string, array<string, Union>> $other_template_types
     * @psalm-pure
     */
    private static function hasTemplateTypes(array $template_types, array $other_template_types): bool
    {
        foreach ($other_template_types as $template_name => $bounds) {
            foreach ($bounds as $defining_class => $_) {
                if (!isset($template_types[$template_name][$defining_class])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The bounds of the templates other than the method's in a closure of the method, read from the closure the
     * object it was called on made
     *
     * @param array<string, non-empty-array<string, Union>> $method_template_types
     */
    private static function inferClassTemplateBounds(
        StatementsAnalyzer $statements_analyzer,
        TClosure $erased,
        TClosure $callee,
        array $method_template_types,
    ): ?TemplateResult {
        $class_template_types = self::getClassTemplateTypes(new Union([$erased]), $method_template_types);

        if ($class_template_types === []) {
            return null;
        }

        // a template is read only from the types it stands alone in
        $readable = new Union([$erased]);
        (new AmbiguousTemplateRemover($class_template_types))->traverse($readable);

        if (!self::hasTemplateTypes(
            self::getClassTemplateTypes($readable, $method_template_types),
            $class_template_types,
        )) {
            return null;
        }

        $inferred = new TemplateResult($class_template_types, []);

        // a template in a param is only read without replacing it
        foreach ([true, false] as $replace) {
            TemplateStandinTypeReplacer::fillTemplateResult(
                $readable,
                $inferred,
                $statements_analyzer->codebase,
                $statements_analyzer,
                new Union([$callee]),
                replace: $replace,
            );
        }

        $class_bounds = new TemplateResult([], []);

        foreach ($class_template_types as $template_name => $bounds) {
            foreach ($bounds as $defining_class => $_) {
                $bound = isset($inferred->lower_bounds[$template_name][$defining_class])
                    ? TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
                        $inferred->lower_bounds[$template_name][$defining_class],
                        $statements_analyzer->codebase,
                    )
                    : ($inferred->upper_bounds[$template_name][$defining_class] ?? null)?->type;

                if ($bound === null) {
                    return null;
                }

                $class_bounds->lower_bounds[$template_name][$defining_class] = [new TemplateBound($bound)];
            }
        }

        return $class_bounds;
    }

    /**
     * What func_num_args() returns in a function called with $args: the params a named argument skips count, the
     * named arguments a variadic param collects don't. Null if an argument is unpacked.
     *
     * @param array<PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $params
     * @psalm-mutation-free
     */
    public static function getFuncNumArgs(array $args, array $params): ?int
    {
        $count = 0;

        foreach ($args as $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name === null) {
                $count++;
                continue;
            }

            foreach ($params as $offset => $param) {
                if (!$param->is_variadic && $param->name === $arg->name->name) {
                    $count = max($count, $offset + 1);
                }
            }
        }

        return $count;
    }

    /**
     * The return type of a call of a first-class callable: the templates of the callable the arguments don't bind
     * stand for their defaults or bounds, as in the type of the closure, while those in scope where it's called stay
     *
     * @param array<string, non-empty-array<string, Union>> $callable_template_types
     * @param array<string, array<string, Union>> $callable_template_defaults
     */
    private static function getCallableReturnType(
        Codebase $codebase,
        ?int $arg_count,
        Union $return_type,
        array $callable_template_types,
        TemplateResult $template_result,
        array $callable_template_defaults = [],
    ): Union {
        $bounds_result = new TemplateResult([], []);
        $declared_bounds = new TemplateResult([], []);

        // only the callable's own: the templates of the scope stay
        foreach ($callable_template_types as $template_name => $bounds) {
            $call_bound = match ($template_name) {
                'TFunctionArgCount' => $arg_count === null ? null : Type::getInt(false, $arg_count),
                'TPhpMajorVersion' => Type::getInt(false, $codebase->getMajorAnalysisPhpVersion()),
                'TPhpVersionId' => Type::getInt(false, $codebase->analysis_php_version_id),
                default => null,
            };

            foreach ($bounds as $defining_class => $bound) {
                if (isset($template_result->lower_bounds[$template_name][$defining_class])) {
                    $bounds_result->lower_bounds[$template_name][$defining_class]
                        = $template_result->lower_bounds[$template_name][$defining_class];
                } else {
                    $declared_bounds->lower_bounds[$template_name][$defining_class] = [new TemplateBound(
                        $call_bound ?? $callable_template_defaults[$template_name][$defining_class] ?? $bound,
                    )];
                }
            }
        }

        // a declared bound may be another template of the callable (`@template B of A`), while a template in an
        // inferred one is of the scope, even if it has the same name, as in a recursive call
        $resolved_bounds = [];

        foreach ($declared_bounds->lower_bounds as $template_name => $bounds) {
            foreach ($bounds as $defining_class => [$bound]) {
                $type = $bound->type;

                for ($i = count($declared_bounds->lower_bounds); $i > 1; $i--) {
                    $type = TemplateInferredTypeReplacer::replace($type, $declared_bounds, $codebase);
                }

                $resolved_bounds[$template_name][$defining_class] = [new TemplateBound(
                    TemplateInferredTypeReplacer::replace($type, $bounds_result, $codebase),
                )];
            }
        }

        foreach ($resolved_bounds as $template_name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                $bounds_result->lower_bounds[$template_name][$defining_class] = $bound;
            }
        }

        $return_type = TemplateInferredTypeReplacer::replace($return_type, $bounds_result, $codebase);

        return TypeExpander::expandUnion($codebase, $return_type, null, null, null, true, false, false, true);
    }

    /**
     * The templates of a function or method a call of its first-class callable binds: not those of its purity
     *
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @return array<string, non-empty-array<string, Union>>
     * @psalm-pure
     */
    private static function getInferableTemplateTypes(array $template_types): array
    {
        $inferable = [];

        foreach ($template_types as $template_name => $bounds) {
            $type_bounds = array_filter($bounds, static fn(Union $bound): bool => !Capabilities::isPurityType($bound));

            if ($type_bounds !== []) {
                $inferable[$template_name] = $type_bounds;
            }
        }

        return $inferable;
    }

    /**
     * The types a template, or key-of<T> or value-of<T> (of properties-of<T> too), is called as: its bound
     *
     * @return list<Atomic>
     */
    private static function getTemplateCalledTypes(
        StatementsAnalyzer $statements_analyzer,
        TTemplateParam|TTemplateKeyOf|TTemplateValueOf|TKeyOf|TValueOf $template,
    ): array {
        if (!$template instanceof TTemplateParam) {
            return array_values(TypeExpander::expandTemplateKeyOfAndValueOf(
                $statements_analyzer->codebase,
                new Union([$template]),
            )->getAtomicTypes());
        }

        $as_types = array_values($template->as->getAtomicTypes());

        // a type template the enclosing function-like inherits its purity from
        // (`@psalm-purity-from-template T`): calling it is deferred to the callers
        if (!in_array(
            $template->param_name,
            CallPurityResolver::getEnclosingPurityTemplates($statements_analyzer),
            true,
        )) {
            return $as_types;
        }

        // the call is still checked and typed like a call of the closure it is bound to
        return array_map(
            static fn(Atomic $as_type_part): Atomic => $as_type_part instanceof TClosure
                || $as_type_part instanceof TCallable
                ? $as_type_part->setPurity(Capabilities::NONE)
                : $as_type_part,
            $as_types,
        );
    }

    /**
     * The function called on a mixed value may do anything
     */
    private static function reportCallOfMixed(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $stmt,
        TMixed $var_type_part,
        FunctionCallInfo $function_call_info,
    ): void {
        $function_call_info->has_unknown_callee = true;

        IssueBuffer::maybeAdd(
            new MixedFunctionCall(
                'Cannot call function on ' . $var_type_part->getId(),
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        $function_call_info->addCallable(Capabilities::ALL);

        $statements_analyzer->signalMutation(
            Capabilities::ALL,
            $context,
            'function call on ' . $var_type_part->getId(),
            ImpureFunctionCall::class,
            $stmt,
        );
    }

    /**
     * The call of a closure, or of a callable of a known signature: what it requires, and the type it returns
     */
    private static function analyzeCallOfAClosure(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr\FuncCall $real_stmt,
        PhpParser\Node\Expr $function_name,
        TClosure|TCallable $var_type_part,
        FunctionCallInfo $function_call_info,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $source = $statements_analyzer->getSource();

        // the first-class callable of a native function with several signatures has only the first
        if ($var_type_part instanceof TClosure && !$stmt->isFirstClassCallable()) {
            $var_type_part = PartialApplicationAnalyzer::getCallMapSignature(
                $statements_analyzer,
                $stmt->getArgs(),
                $var_type_part,
            ) ?? $var_type_part;
        }

        $closure_capabilities = self::analyzeClosureCallCapabilities(
            $statements_analyzer,
            $context,
            $stmt,
            $real_stmt,
            $function_name,
            $var_type_part,
            $function_call_info,
        );

        if ($function_name instanceof PhpParser\Node\Expr\Variable
            && is_string($function_name->name)
            && $source instanceof ClosureAnalyzer
            && $source->getRecursiveVarId() === '$' . $function_name->name
        ) {
            // a recursive call of the closure being analysed: not a mutation of its own
        } else {
            $statements_analyzer->signalMutation(
                $closure_capabilities,
                $context,
                'function call on ' . $var_type_part->getId(),
                ImpureFunctionCall::class,
                $stmt,
                self::isPurityWildcardCandidate($statements_analyzer, $function_name, $var_type_part)
                    ? Capabilities::NONE
                    : null,
            );
        }

        // the only callable called infers its templates from the arguments, see getCallableTemplateSignature(): one
        // of several takes and returns what the bounds of its templates allow
        $var_type_part = CallableTemplates::atBounds($codebase, $var_type_part);

        if ($function_call_info->has_callable) {
            $function_call_info->other_callees_params[] = $function_call_info->function_params;
        }

        $function_call_info->function_params = $var_type_part->params;
        $function_call_info->checked_method = null;
        $function_call_info->has_callable = true;

        // the type variables the closure returns resolve as those a method call returns
        $closure_return_type = self::getReturnTypeOfClosureCall($context, $var_type_part);
        $closure_return_type = $closure_return_type
            ? TypeVariableTracker::resolveTypeVariables($closure_return_type, $codebase)
            : null;

        self::addToTypeOfCall($statements_analyzer, $real_stmt, $closure_return_type);

        if ($var_type_part->callable_id !== null) {
            // Collect every known underlying id. When the call target is a union of
            // distinct callables, any of them may run, so the taint behavior of all
            // of them is re-dispatched on invocation (an over-approximation, which is
            // the sound direction for taint). Callables with no known id contribute
            // nothing to re-dispatch and are simply skipped.
            $function_call_info->addCallableId($var_type_part->callable_id);
        }
    }

    /**
     * The capabilities of calling the closure, and the checks of the global state its arguments pass it. What it may
     * write is recorded in $function_call_info: what it writes of its own object is what it writes of the caller's
     * `$this` only for a closure created in this scope, else of another object.
     *
     * @return CapabilitySet
     */
    private static function analyzeClosureCallCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr\FuncCall $real_stmt,
        PhpParser\Node\Expr $function_name,
        TClosure|TCallable $closure,
        FunctionCallInfo $function_call_info,
    ): int {
        // the purity of the closure, where a purity template the enclosing function-like
        // inherits its purity from requires nothing: that is deferred to its callers
        $closure_capabilities = CallPurityResolver::resolvePurity($closure->purity, $statements_analyzer);

        // a closure created in this scope: what it does to the variables it captured
        // by reference, and through its by-reference parameters, stays in this scope
        if ($statements_analyzer->node_data->isPureCompatible($function_name)) {
            // its `$this` is the caller's: what it writes of it is forgotten, as after a method called on `$this`
            if ($closure instanceof TClosure
                && !$stmt->isFirstClassCallable()
                && ($closure_capabilities & Capabilities::WRITE_THIS_PROPS) !== 0
                && isset($context->vars_in_scope['$this'])
                && !self::isStaticClosure($statements_analyzer, $closure)
            ) {
                // a property the constructor initialised stays initialised: the initialisation pass only forgets
                // the memoized results of the methods, as after a callable that may write `$this`
                $context->removeMutableObjectVars(
                    $context->collect_initializations,
                    Capabilities::WRITE_THIS_PROPS,
                    object_var_id: '$this',
                );
            }

            $closure_capabilities &= ~Capabilities::RECEIVER_LOCAL;
        }

        $closure_capabilities = ByRefArgumentAnalyzer::adjustCapabilities(
            $statements_analyzer,
            $context,
            $closure_capabilities,
            $closure->params,
            $stmt->isFirstClassCallable() ? [] : $stmt->getArgs(),
        );

        if (!$stmt->isFirstClassCallable()) {
            if (($closure_capabilities & Capabilities::READ_GLOBALS) !== 0) {
                $real_stmt->setAttribute(GlobalStateAnalyzer::ATTRIBUTE, true);
            }

            // what the closure was made of may hand its arguments over
            if ($closure instanceof TClosure && $closure->callable_id !== null) {
                ObjectHandOffAnalyzer::analyzeClosureCall(
                    $statements_analyzer,
                    $context,
                    $closure->callable_id,
                    $stmt->getArgs(),
                    $function_name,
                );
            }

            $function_call_info->closure_argument_checks[] = [$closure->params, $closure_capabilities];
        }

        $function_call_info->addCallable(...(self::getFreshClosureMemoizedEffects(
            $statements_analyzer,
            $context,
            $stmt,
            $function_name,
            $closure,
        ) ?? [MethodCallPurityAnalyzer::getCapabilitiesForReceiver($closure_capabilities, false, false)]));

        return $closure_capabilities;
    }

    /** @psalm-pure */
    private static function hasCallableWithSignature(Union $callee_type): bool
    {
        foreach ($callee_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TClosure
                || $atomic_type instanceof TCallable
                || ($atomic_type instanceof TCallableObject && $atomic_type->callable !== null)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Of a closure created in this scope, what calling it forgets of the memoized results when what its body does is
     * known: as much as its calls and writes would where it is called (see
     * MethodCallPurityAnalyzer::getMemoizedResultsKeptByClosureCall())
     *
     * @return array{CapabilitySet, array<string, true>}|null
     */
    private static function getFreshClosureMemoizedEffects(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr $function_name,
        TClosure|TCallable $closure,
    ): ?array {
        $codebase = $statements_analyzer->codebase;

        // without remembered property assignments, its calls of named functions forget them
        if (!$closure instanceof TClosure
            || $stmt->isFirstClassCallable()
            || !$codebase->config->remember_property_assignments_after_call
            || !$statements_analyzer->node_data->isPureCompatible($function_name)
        ) {
            return null;
        }

        $closure_storage = self::getStorageOfClosureOfScope($statements_analyzer, $closure);

        return $closure_storage === null
            ? null
            : MethodCallPurityAnalyzer::getMemoizedResultsKeptByClosureCall($context, $codebase, $closure_storage);
    }

    /**
     * The deprecated and internal functions a call, or a closure of the function (`f(...)`), uses
     */
    private static function checkDeprecatedOrInternalFunction(
        StatementsAnalyzer $statements_analyzer,
        FunctionCallInfo $function_call_info,
        CodeLocation $code_location,
        Context $context,
    ): void {
        $function_storage = $function_call_info->function_storage;

        if ($function_storage) {
            if ($function_storage->deprecated && $function_call_info->function_id) {
                IssueBuffer::maybeAdd(
                    new DeprecatedFunction(
                        'The function ' . $function_call_info->function_id . ' has been marked as deprecated',
                        $code_location,
                        $function_call_info->function_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            if ($function_storage->experimental
                && $function_call_info->function_id !== null
                && ExperimentalCodeUse::isReported($statements_analyzer, $context->self, null, $code_location)
            ) {
                IssueBuffer::maybeAdd(
                    new ExperimentalFunction(
                        'The function ' . $function_call_info->function_id . ' has been marked as experimental',
                        $code_location,
                        $function_call_info->function_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            if ($function_call_info->function_id !== null && !$context->collect_initializations) {
                $caller_identifier = $statements_analyzer->getFullyQualifiedFunctionMethodOrNamespaceName() ?? '';

                if (!NamespaceAnalyzer::isWithinAny($caller_identifier, $function_storage->internal)) {
                    IssueBuffer::maybeAdd(
                        new InternalFunction(
                            'The function ' . $function_call_info->function_id . ' is internal to '
                                . InternalClass::listToPhrase($function_storage->internal)
                                . ' but called from ' . ($caller_identifier ?: 'root namespace'),
                            $code_location,
                            $function_call_info->function_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }
        }

        // a builtin a PHP version deprecates, whether or not a stub declares it
        $deprecation_message = $function_call_info->function_id !== null
            && $function_call_info->in_call_map
            && !$function_storage?->deprecated
                ? PhpDeprecations::getFunctionMessage($function_call_info->function_id)
                : null;

        if ($deprecation_message !== null && $function_call_info->function_id !== null) {
            IssueBuffer::maybeAdd(
                new DeprecatedFunction($deprecation_message, $code_location, $function_call_info->function_id),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * A static closure has no `$this`: its `write-this-props` is only its writes to the variables it captured by
     * reference, directly or through the closures it calls
     */
    private static function isStaticClosure(StatementsAnalyzer $statements_analyzer, TClosure $closure): bool
    {
        return self::getStorageOfClosureOfScope($statements_analyzer, $closure)?->is_static === true;
    }

    /**
     * The storage of a closure created in this scope, so declared in the file analysed
     */
    private static function getStorageOfClosureOfScope(
        StatementsAnalyzer $statements_analyzer,
        TClosure $closure,
    ): ?FunctionStorage {
        return $closure->callable_id === null
            ? null
            : $statements_analyzer->codebase->file_storage_provider
                ->get($statements_analyzer->getFilePath())
                ->functions[$closure->callable_id] ?? null;
    }

    /**
     * `[$object, 'a'|'b']` is the callable array of each of the names
     *
     * @return non-empty-list<Atomic>|null
     * @psalm-pure
     */
    private static function splitCallableArrayByMethodName(TKeyedArray $array): ?array
    {
        if (count($array->properties) !== 2
            || !isset($array->properties[0], $array->properties[1])
            || $array->properties[1]->possibly_undefined
            || count($method_names = $array->properties[1]->getAtomicTypes()) < 2
            || !array_all(
                $method_names,
                static fn(Atomic $method_name): bool => $method_name instanceof TLiteralString,
            )
        ) {
            return null;
        }

        $object = $array->properties[0];

        return array_map(
            static fn(Atomic $method_name): Atomic => $array->setProperties([
                0 => $object,
                1 => new Union([$method_name]),
            ]),
            array_values($method_names),
        );
    }

    private static function getAnalyzeNamedExpression(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr\FuncCall $real_stmt,
        PhpParser\Node\Expr $function_name,
        Context $context,
    ): FunctionCallInfo {
        $function_call_info = new FunctionCallInfo();

        $codebase = $statements_analyzer->codebase;

        $was_in_call = $context->inside_call;
        $context->inside_call = true;

        if (ExpressionAnalyzer::analyze($statements_analyzer, $function_name, $context) === false) {
            $context->inside_call = $was_in_call;

            return $function_call_info;
        }

        $context->inside_call = $was_in_call;

        $function_call_info->closure_written_var_ids = ClosureAnalyzer::analyzeVarIdsWrittenByCall(
            $statements_analyzer,
            $context,
            $function_name,
        );

        if ($stmt_name_type = $statements_analyzer->node_data->getType($function_name)) {
            if ($stmt_name_type->isNull()) {
                IssueBuffer::maybeAdd(
                    new NullFunctionCall(
                        'Cannot call function on null value',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                return $function_call_info;
            }

            if ($stmt_name_type->isNullable()) {
                IssueBuffer::maybeAdd(
                    new PossiblyNullFunctionCall(
                        'Cannot call function on possibly null value',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $invalid_function_call_types = [];
            $has_valid_function_call_type = false;

            $var_atomic_types = $stmt_name_type->getAtomicTypes();

            UnionReceiverAssertions::startCall(
                $stmt,
                $context,
                count($var_atomic_types),
                array_any(
                    $var_atomic_types,
                    static fn(Atomic $type): bool => UnionReceiverAssertions::hasSeveralBounds($type)
                        || ($type instanceof TKeyedArray && self::splitCallableArrayByMethodName($type) !== null),
                ),
            );

            while ($var_atomic_types) {
                $var_type_part = array_shift($var_atomic_types);

                $called_types = self::getCalledTypesOf($statements_analyzer, $var_type_part);

                if ($called_types !== null) {
                    $var_atomic_types = [...$called_types[0], ...$var_atomic_types, ...$called_types[1]];
                    continue;
                }

                if ($var_type_part instanceof TClosure || $var_type_part instanceof TCallable) {
                    self::analyzeCallOfAClosure(
                        $statements_analyzer,
                        $context,
                        $stmt,
                        $real_stmt,
                        $function_name,
                        $var_type_part,
                        $function_call_info,
                    );
                    $has_valid_function_call_type = true;
                } elseif ($var_type_part instanceof TMixed) {
                    $has_valid_function_call_type = true;

                    self::reportCallOfMixed($statements_analyzer, $context, $stmt, $var_type_part, $function_call_info);
                    self::addToTypeOfCall($statements_analyzer, $real_stmt, null);
                } elseif ($var_type_part instanceof TCallableObject
                    || ($var_type_part instanceof TNamedObject
                        && array_any(
                            $var_type_part->extra_types,
                            static fn(Atomic $extra_type): bool => $extra_type instanceof TCallableObject,
                        ))
                ) {
                    $has_valid_function_call_type = true;
                    $function_call_info->arguments_counted = true;
                    self::analyzeInvokeCall(
                        $statements_analyzer,
                        $stmt,
                        $real_stmt,
                        $function_name,
                        $context,
                        $var_type_part,
                    );
                } elseif ($var_type_part instanceof TCallableString
                    || ($var_type_part instanceof TNamedObject && $var_type_part->value === 'Closure')
                    || ($var_type_part instanceof TObjectWithProperties && isset($var_type_part->methods['__invoke']))
                ) {
                    // this is fine, but the callee is unknown, so it may do anything
                    $has_valid_function_call_type = true;
                    $function_call_info->has_unknown_callee = true;
                    $function_call_info->addCallable(Capabilities::ALL);

                    $statements_analyzer->signalMutation(
                        Capabilities::ALL,
                        $context,
                        'function call on ' . $var_type_part->getId(),
                        ImpureFunctionCall::class,
                        $stmt,
                    );

                    // next to a callable declared with a signature, a callable-string is its string form:
                    // that part gives the type
                    if (!$var_type_part instanceof TCallableString
                        || !self::hasCallableWithSignature($stmt_name_type)
                    ) {
                        self::addToTypeOfCall($statements_analyzer, $real_stmt, null);
                    }
                } elseif ($var_type_part instanceof TString
                    || $var_type_part instanceof TArray
                    || ($var_type_part instanceof TKeyedArray
                        && count($var_type_part->properties) === 2)
                ) {
                    $potential_method_id = null;

                    if ($var_type_part instanceof TKeyedArray) {
                        self::analyzeKeyedArrayCallable(
                            $statements_analyzer,
                            $context,
                            $stmt,
                            $function_name,
                            $var_type_part,
                            $function_call_info,
                            $real_stmt,
                        );
                        $has_valid_function_call_type = true;
                        continue;
                    }

                    if ($var_type_part instanceof TLiteralString) {
                        if (!$var_type_part->value) {
                            $invalid_function_call_types[] = '\'\'';
                            continue;
                        }

                        // each of the names may be called
                        $callable_id = CallableStringResolver::resolveUse(
                            $statements_analyzer,
                            $var_type_part->value,
                            $context,
                            new CodeLocation($statements_analyzer, $function_name),
                        );

                        if ($callable_id instanceof MethodIdentifier) {
                            $potential_method_id = $callable_id;
                        } else {
                            $function_call_info->new_function_name = new VirtualFullyQualified(
                                $var_type_part->value,
                                $function_name->getAttributes(),
                            );
                            $function_call_info->function_names[] = $function_call_info->new_function_name;
                        }
                    }

                    if ($potential_method_id) {
                        $function_call_info->callable_methods[] = [
                            $potential_method_id,
                            null,
                        ];
                    }

                    // this is also kind of fine
                    $has_valid_function_call_type = true;

                    self::signalCallableArrayCall(
                        $statements_analyzer,
                        $context,
                        $stmt,
                        $function_name,
                        $var_type_part,
                        $potential_method_id,
                        $function_call_info,
                        $real_stmt,
                    );
                } elseif ($var_type_part instanceof TNull) {
                    // handled above
                } elseif ($var_type_part instanceof TNamedObject
                    && self::mayMissingClassInvoke($statements_analyzer, $context, $function_name, $var_type_part)
                ) {
                    $has_valid_function_call_type = true;
                    $statements_analyzer->analysis_stopped = true;
                } elseif (!$var_type_part instanceof TNamedObject
                    || ($invoke_member = CallableTypeComparator::getInvokeMember($codebase, $var_type_part)) === null
                    || !$codebase->classlikes->classOrInterfaceOrEnumExists($invoke_member->value, null, $context)
                ) {
                    $invalid_function_call_types[] = (string)$var_type_part;
                } else {
                    $has_valid_function_call_type = true;
                    $function_call_info->arguments_counted = true;
                    self::analyzeInvokeCall(
                        $statements_analyzer,
                        $stmt,
                        $real_stmt,
                        $function_name,
                        $context,
                        $var_type_part,
                    );
                }
            }

            if ($invalid_function_call_types !== []) {
                $var_type_part = reset($invalid_function_call_types);

                if ($has_valid_function_call_type) {
                    IssueBuffer::maybeAdd(
                        new PossiblyInvalidFunctionCall(
                            'Cannot treat type ' . $var_type_part . ' as callable',
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                } elseif ($stmt_name_type->isNever()) {
                    ExpressionAnalyzer::reportNoValue($statements_analyzer, $stmt_name_type, $stmt, 'call');
                } else {
                    IssueBuffer::maybeAdd(
                        new InvalidFunctionCall(
                            'Cannot treat type ' . $var_type_part . ' as callable',
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                if (!$stmt_name_type->isFromTypeVariable()) {
                    return $function_call_info;
                }
            }

            if ($stmt_name_type->parent_nodes
                && $statements_analyzer->getTaintFlowGraphWithSuppressed()
                && !self::isOnlyObjects($stmt_name_type)
                && (!self::isOnlyLiteralMethodsOfObjects($stmt_name_type)
                    || $stmt_name_type->containsFromTypeVariable())
            ) {
                self::taintDynamicCall($statements_analyzer, $context, $stmt, $function_name, $stmt_name_type);
            }
        }

        return $function_call_info;
    }

    private static function analyzeKeyedArrayCallable(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr $function_name,
        TKeyedArray $var_type_part,
        FunctionCallInfo $function_call_info,
        PhpParser\Node\Expr\FuncCall $real_stmt,
    ): void {
        $codebase = $statements_analyzer->codebase;

        foreach (CallableTypeComparator::expandUnionBoundClassStringPair($var_type_part) ?? [$var_type_part] as $pair) {
            $pair_method_id = CallableTypeComparator::getCallableMethodIdFromTKeyedArray(
                $pair,
                $codebase,
                $context->calling_method_id,
                $statements_analyzer->getFilePath(),
            );

            if ($pair_method_id instanceof MethodIdentifier) {
                $codebase->methodExists(
                    $pair_method_id,
                    $context->calling_method_id,
                    null,
                    $statements_analyzer,
                    $statements_analyzer->getFilePath(),
                );
                $function_call_info->callable_methods[] = [
                    $pair_method_id,
                    array_values($pair->properties)[0],
                ];
            } else {
                $pair_method_id = null;
            }

            self::signalCallableArrayCall(
                $statements_analyzer,
                $context,
                $stmt,
                $function_name,
                $pair,
                $pair_method_id,
                $function_call_info,
                $real_stmt,
            );
        }
    }

    /**
     * Whoever controls the name of the function called runs any function
     */
    private static function taintDynamicCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr $function_name,
        Union $function_name_type,
    ): void {
        if (!$statements_analyzer->taint_flow_graph) {
            return;
        }

        assert($statements_analyzer->data_flow_graph !== null);
        $arg_location = new CodeLocation($statements_analyzer, $function_name);

        $custom_call_sink = DataFlowNode::getForCallableArg(
            'dynamic-function-call',
            'variable-call',
            0,
            $arg_location,
            TaintKind::INPUT_CALLABLE,
        );

        $statements_analyzer->taint_flow_graph->addSink($custom_call_sink);

        [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($stmt, $context);

        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0) {
            $taint_source = $custom_call_sink->setTaints($taints);
            $statements_analyzer->taint_flow_graph->addSource($taint_source);
        }

        foreach ($function_name_type->parent_nodes as $parent_node) {
            $statements_analyzer->data_flow_graph->addPath(
                $parent_node,
                $custom_call_sink,
                'call',
                $added_taints,
                $removed_taints,
            );
        }
    }

    /**
     * Whether only a class that is missing, which is reported, may have the __invoke() of an object
     */
    private static function mayMissingClassInvoke(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $callee,
        TNamedObject $type,
    ): bool {
        if (CallableTypeComparator::getInvokeMember($statements_analyzer->codebase, $type) !== null) {
            return false;
        }

        return array_any(
            [$type, ...array_values($type->getIntersectionTypes())],
            static fn(Atomic $part): bool => $part instanceof TNamedObject
                && ClassLikeAnalyzer::isOfAMissingClass(
                    $statements_analyzer,
                    $context,
                    new CodeLocation($statements_analyzer, $callee),
                    $part,
                ),
        );
    }

    private static function analyzeInvokeCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr\FuncCall $real_stmt,
        PhpParser\Node\Expr $function_name,
        Context $context,
        Atomic $atomic_type,
    ): void {
        // a first-class callable of a method is looked up in the first member of an intersection only
        if ($stmt->isFirstClassCallable() && $atomic_type instanceof TNamedObject) {
            $atomic_type = CallableTypeComparator::getInvokeMember($statements_analyzer->codebase, $atomic_type)
                ?? $atomic_type;
        }

        $union_receiver_assertions = UnionReceiverAssertions::forCall($stmt, $context);
        $union_receiver_assertions?->startCallee($context);

        $fake_method_call = new VirtualMethodCall(
            $function_name,
            new VirtualIdentifier('__invoke', $function_name->getAttributes()),
            $stmt->args,
        );

        $suppressed_issues = $statements_analyzer->getSuppressedIssues();

        if (!isset($suppressed_issues['InternalMethod'])) {
            $statements_analyzer->addSuppressedIssues(['InternalMethod']);
        }

        // `__invoke` is called on this part of the type of the callee only
        $function_name_type = $statements_analyzer->node_data->getType($function_name);
        $statements_analyzer->node_data->setType($function_name, new Union([$atomic_type]));

        MethodCallAnalyzer::analyze(
            $statements_analyzer,
            $fake_method_call,
            $context,
            false,
        );

        $union_receiver_assertions?->endCallee($context);

        if ($function_name_type !== null) {
            $statements_analyzer->node_data->setType($function_name, $function_name_type);
        }

        if (!isset($suppressed_issues['InternalMethod'])) {
            $statements_analyzer->removeSuppressedIssues(['InternalMethod']);
        }

        GlobalStateAnalyzer::forwardCall($fake_method_call, $real_stmt);

        $fake_method_call_type = $statements_analyzer->node_data->getType($fake_method_call);

        if ($stmt_type = $statements_analyzer->node_data->getType($real_stmt)) {
            $statements_analyzer->node_data->setType(
                $real_stmt,
                Type::combineUnionTypes(
                    $fake_method_call_type ?? Type::getMixed(),
                    $stmt_type,
                ),
            );
        } else {
            $statements_analyzer->node_data->setType(
                $real_stmt,
                $fake_method_call_type ?? Type::getMixed(),
            );
        }
    }

    private static function processAssertFunctionEffects(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Arg $first_arg,
        Context $context,
    ): void {
        $first_arg_value_id = spl_object_id($first_arg->value);

        $assert_clauses = FormulaGenerator::forgetItemsOfMixedVarsOf(
            FormulaGenerator::getFormula(
                $first_arg_value_id,
                $first_arg_value_id,
                $first_arg->value,
                $context->self,
                $statements_analyzer,
                $codebase,
            ),
            $first_arg->value,
            $context,
            $first_arg_value_id,
        );

        AlgebraAnalyzer::checkForParadox(
            $context->clauses,
            $assert_clauses,
            $statements_analyzer,
            $stmt,
            [],
        );

        $simplified_clauses = Algebra::simplifyCNF([...$context->clauses, ...$assert_clauses]);

        $assert_type_assertions = Algebra::getTruthsFromFormula($simplified_clauses);

        $changed_var_ids = [];

        if ($assert_type_assertions !== []) {
            // while in an and, we allow scope to boil over to support
            // statements of the form if ($x && $x->foo())
            [$op_vars_in_scope, $op_references_in_scope] = Reconciler::reconcileKeyedTypes(
                $assert_type_assertions,
                $assert_type_assertions,
                $context->vars_in_scope,
                $context->references_in_scope,
                $changed_var_ids,
                array_map(
                    static fn(array $_): bool => true,
                    $assert_type_assertions,
                ),
                $statements_analyzer,
                $statements_analyzer->getTemplateTypeMap() ?: [],
                $context->inside_loop,
                new CodeLocation($statements_analyzer, $stmt),
            );

            foreach ($changed_var_ids as $var_id => $_) {
                if (isset($context->vars_in_scope[$var_id]) && $context->vars_in_scope[$var_id]->hasMixed()) {
                    $statements_analyzer->removeMixedAssignments($context, $var_id);
                }

                // the assert() that stands for a condition always runs
                if (isset($op_vars_in_scope[$var_id]) && !$stmt->name instanceof VirtualFullyQualified) {
                    $op_vars_in_scope[$var_id] = $op_vars_in_scope[$var_id]->setProperties(['from_docblock' => true]);
                }
            }

            $context->vars_in_scope = $op_vars_in_scope;
            $context->references_in_scope = $op_references_in_scope;
        }

        if ($changed_var_ids !== []) {
            $simplified_clauses = AlgebraAnalyzer::removeReconciledClauses(
                $simplified_clauses,
                $changed_var_ids,
                $context->vars_in_scope,
                $statements_analyzer,
            )[0];
        }

        $context->clauses = $simplified_clauses;
    }

    /**
     * @param array{int, string} $needle_param
     */
    private static function checkStrictParameter(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        array $needle_param,
    ): void {
        $positional_count = 0;
        $names = [];

        foreach ($stmt->getArgs() as $arg) {
            if (!$arg->unpack) {
                if ($arg->name === null) {
                    ++$positional_count;
                } else {
                    $names[$arg->name->name] = true;
                }

                continue;
            }

            // a sealed shape unpacks one argument per key (`call_user_func_array('in_array', [$n, $h])`)
            $unpacked_type = $statements_analyzer->node_data->getType($arg->value);
            $shape = $unpacked_type !== null && $unpacked_type->isSingleAtomic()
                ? $unpacked_type->getSingleAtomic()
                : null;

            if (!$shape instanceof TKeyedArray || $shape->fallback_params !== null) {
                return;
            }

            foreach ($shape->properties as $key => $property) {
                if ($property->possibly_undefined) {
                    return;
                }

                if (is_int($key)) {
                    ++$positional_count;
                } else {
                    $names[$key] = true;
                }
            }
        }

        [$needle_position, $needle_name] = $needle_param;

        // array_keys() without a search value doesn't compare
        if (($positional_count <= $needle_position && !isset($names[$needle_name]))
            || $positional_count > 2
            || isset($names['strict'])
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new MissingStrictParameter(
                $function_id . '() is called without $strict, so it compares with ==',
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    private static function checkFunctionCallPurity(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr\FuncCall $real_stmt,
        PhpParser\Node $function_name,
        FunctionCallInfo $function_call_info,
        Context $context,
        TemplateResult $template_result,
        bool $has_other_callees,
        bool &$may_have_effect,
    ): void {
        $config = $codebase->config;

        if (!$context->collect_initializations
            && ($context->isExternalMutationFree()
                || $codebase->reportsUselessCode()
                || !$config->remember_property_assignments_after_call
                || ($statements_analyzer->getSource() instanceof FunctionLikeAnalyzer
                    && $statements_analyzer->getSource()->track_mutations))
        ) {
            $must_use = true;

            // a builtin whose stub says which templates its purity comes from is taken at its word
            $purity_from_stub = $function_call_info->in_call_map
                && $function_call_info->is_stubbed
                && $function_call_info->function_storage
                && $function_call_info->function_storage->purity_from_templates !== [];

            if ($function_call_info->function_id && $function_call_info->in_call_map && !$purity_from_stub) {
                $mutations = $codebase->functions->getCallMapFunctionCapabilities(
                    $statements_analyzer,
                    $codebase,
                    $function_call_info->function_id,
                    $stmt->getArgs(),
                    $must_use,
                );
            } elseif ($function_call_info->function_storage) {
                // @psalm-purity-from-template: plus the capabilities of the closures passed
                $mutations = CallPurityResolver::getCallCapabilities(
                    $statements_analyzer,
                    $codebase,
                    $function_call_info->function_storage,
                    CallPurityResolver::getOwnCapabilities(
                        $codebase,
                        $function_call_info->function_storage,
                        $template_result,
                    ),
                    $template_result,
                    args: $stmt->getArgs(),
                );
            } else {
                $mutations = null;
            }

            if ($mutations !== null) {
                // what this call reads, not what it writes through its by-reference arguments
                $reads_globals = ($mutations & Capabilities::READ_GLOBALS) !== 0;

                $mutations = ByRefArgumentAnalyzer::adjustCapabilities(
                    $statements_analyzer,
                    $context,
                    $mutations,
                    $function_call_info->function_params,
                    $stmt->getArgs(),
                );

                $statements_analyzer->signalMutation(
                    $mutations,
                    $context,
                    'function call on ' . ($function_call_info->function_id ?? 'unknown function'),
                    ImpureFunctionCall::class,
                    $stmt,
                    null,
                    false,
                    $function_call_info->function_storage,
                );

                if ($function_call_info->function_storage !== null) {
                    ObjectHandOffAnalyzer::analyzeCall(
                        $statements_analyzer,
                        $context,
                        $function_call_info->function_storage,
                        $stmt->getArgs(),
                    );
                }

                if ($reads_globals) {
                    $real_stmt->setAttribute(GlobalStateAnalyzer::ATTRIBUTE, true);
                }

                GlobalStateAnalyzer::checkArguments(
                    $statements_analyzer,
                    $context,
                    $stmt->getArgs(),
                    $function_call_info->function_params,
                    $mutations,
                    ImpureFunctionCall::class,
                    'function ' . ($function_call_info->function_id ?? 'unknown function'),
                );

                NewAnalyzer::addCalleeCapabilities($real_stmt, $has_other_callees ? Capabilities::ALL : $mutations);

                if (!$config->remember_property_assignments_after_call) {
                    $context->removeMutableObjectVars(false, $mutations);
                }
            }
            $is_unused = $codebase->reportsUselessCode()
                && !$context->inside_conditional
                && !$context->inside_unset
                && !$context->insideUse();

            if (($is_unused || $codebase->alter_code)
                && $function_call_info->function_id
                && $must_use
                // another callee of the union may have an effect
                && !$has_other_callees
                && $mutations === Capabilities::NONE
                && ($function_call_info->function_storage->assertions ?? []) === []
                && !self::isGivenAClosureWritingByReference($stmt->getArgs())
                && !ArgumentsAnalyzer::passesByReference(
                    $function_call_info->function_params ?? [],
                    $stmt->getArgs(),
                )
                // a pure function that never returns is called to stop there
                && !$function_call_info->function_storage?->return_type?->isNever()
                && !$function_call_info->function_storage?->signature_return_type?->isNever()
            ) {
                // it may be called to check its arguments
                $may_have_effect = (bool) $function_call_info->function_storage?->throws;

                if ($is_unused) {
                    IssueBuffer::maybeAdd(
                        new UnusedFunctionCall(
                            'The call to ' . $function_call_info->function_id . (
                                // the #[NoDiscard] check reports the same text, so that both reports are one
                                $function_call_info->function_storage?->no_discard
                                    ? ' is not used'
                                    : ' seems to have no effect, its result is not used'
                            ),
                            new CodeLocation($statements_analyzer, $function_name),
                            $function_call_info->function_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }
        }
    }

    /**
     * Whether an argument is a closure that captures a variable by reference: the call may be made for what the
     * closure writes to it, which its purity leaves out (see CallPurityResolver::getArgumentPurity())
     *
     * @param list<PhpParser\Node\Arg> $args
     * @psalm-pure
     */
    private static function isGivenAClosureWritingByReference(array $args): bool
    {
        return array_any(
            $args,
            static fn(PhpParser\Node\Arg $arg): bool => $arg->value instanceof PhpParser\Node\Expr\Closure
                && array_any($arg->value->uses, static fn(PhpParser\Node\ClosureUse $use): bool => $use->byRef),
        );
    }

    /**
     * A call of a closure or callable with the default purity (`impure`) found in a parameter of
     * the function or method being analysed (`$f()`, `$fs[0]()`, `foreach ($fs as $f) { $f(); }`):
     * with a `_` purity there (`Closure[_]`), the call would be charged to the callers, so it is left
     * out of the purity inferred for the function-like, which records where `--alter` adds the `_`
     * along with the purity annotation ({@see PurityWildcardInference}).
     */
    private static function isPurityWildcardCandidate(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $function_name,
        TClosure|TCallable $var_type_part,
    ): bool {
        // only the default purity of a closure type: one written out was chosen deliberately
        if (!$var_type_part->hasFixedPurity() || $var_type_part->getCapabilities() !== Capabilities::ALL) {
            return false;
        }

        $found = PurityWildcardInference::getParamPath($statements_analyzer, $function_name);

        if ($found === null) {
            return false;
        }

        [$source, $param_name, $steps] = $found;

        return PurityWildcardInference::record($source, $param_name, PurityWildcardPaths::closure($steps));
    }

    /**
     * Reports the return value of a `#[\NoDiscard]` function being discarded at a call site.
     *
     * @see NoDiscardAnalyzer::isDiscardReported() for when this applies.
     */
    private static function checkFunctionNoDiscard(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node $function_name,
        FunctionCallInfo $function_call_info,
        Context $context,
    ): void {
        if ($function_call_info->function_id === null
            || $function_call_info->function_storage === null
            || !NoDiscardAnalyzer::isDiscardReported(
                $context,
                $function_call_info->function_storage,
                false,
            )
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new UnusedFunctionCall(
                'The call to ' . $function_call_info->function_id . ' is not used',
                new CodeLocation($statements_analyzer, $function_name),
                $function_call_info->function_id,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * A reference in the list given to call_user_func_array() (`[&$a]`) changes the variable when the callee takes
     * it by reference. A callable type or an unknown callee may do that. A known function that takes it by value
     * leaves it unchanged, and one that takes it by reference assigned it already, as did `__invoke()` of an
     * invoked object.
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function forgetVarsPassedByReferenceToUnknownParams(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        FunctionCallInfo $function_call_info,
        Context $context,
    ): void {
        $params = $function_call_info->function_params;

        if ($function_call_info->function_id !== null
            || ($function_call_info->arguments_counted && $params === null)
        ) {
            return;
        }

        foreach ($args as $offset => $arg) {
            if (!$arg->byRef || ArgumentsAnalyzer::getParamOfArg($params ?? [], $arg, $offset)?->by_ref) {
                continue;
            }

            AssignmentAnalyzer::assignByRefParam(
                $statements_analyzer,
                $arg->value,
                Type::getMixed(),
                Type::getMixed(),
                $context,
                false,
            );
        }
    }

    /**
     * Whether the result of the call is the same as that of the next call with the same arguments, while none of
     * the variables passed is assigned: the function is pure, writes no argument and is given no object, whose
     * state may change while the variable holding it does not
     */
    private static function isMemoizable(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\FuncCall $stmt,
        Union $stmt_type,
        FunctionCallInfo $function_call_info,
    ): bool {
        if ($function_call_info->function_id === null || $function_call_info->hasByReferenceParameters()) {
            return false;
        }

        foreach ($stmt->getArgs() as $arg) {
            if ($arg->value instanceof PhpParser\Node\Expr\Variable) {
                $arg_type = $statements_analyzer->node_data->getType($arg->value);

                if ($arg_type === null || $arg_type->canContainObjectType($codebase)) {
                    return false;
                }
            }
        }

        if (!$function_call_info->in_call_map) {
            return $function_call_info->function_storage?->isPure() === true;
        }

        // a builtin returning a bool (`is_int()`, `in_array()`, `defined()`) tells what it found through the assertions
        // on its arguments, which AssertionFinder no longer makes for a remembered call; a builtin without arguments
        // (`get_defined_vars()`, `func_get_args()`) reads the scope, which no argument tracks
        if ($stmt->getArgs() === []
            || isset(self::ARGUMENT_ASSERTING_BUILTINS[strtolower($function_call_info->function_id)])
            || array_all($stmt_type->getAtomicTypes(), static fn(Atomic $atomic): bool => $atomic instanceof TBool)
        ) {
            return false;
        }

        // the capabilities of a function of the call map depend on the arguments of the call
        return $codebase->functions->getCallMapFunctionCapabilities(
            $statements_analyzer,
            $codebase,
            $function_call_info->function_id,
            $stmt->getArgs(),
        ) === Capabilities::NONE;
    }

    /**
     * Only a string or an array can name the function a call calls: a closure or an invokable object can't be
     * chosen by the client, whatever data it was built from.
     *
     * @psalm-pure
     */
    public static function isOnlyObjects(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            // a template is one of the types it is bounded by (`T of Traversable`)
            if ($atomic instanceof TTemplateParam) {
                if (!self::isOnlyObjects($atomic->as)) {
                    return false;
                }

                continue;
            }

            if (!$atomic instanceof TNamedObject && !$atomic instanceof TObject) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-pure
     */
    private static function isOnlyLiteralMethodsOfObjects(Union $type): bool
    {
        // the object of `[$object, 'method']` gives the class, not the name of what is called
        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TKeyedArray
                || !isset($atomic->properties[0], $atomic->properties[1])
                || !self::isOnlyObjects($atomic->properties[0])
                || !$atomic->properties[1]->allStringLiterals()
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * `array_key_exists()` of a key that the array, whose keys are all ints, can't have
     */
    private static function checkArrayKeyExistsKey(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
    ): void {
        $args = $stmt->getArgs();

        if (!isset($args[0], $args[1])) {
            return;
        }

        $key_type = $statements_analyzer->node_data->getType($args[0]->value);
        $array_type = $statements_analyzer->node_data->getType($args[1]->value);

        if ($key_type === null
            || $array_type === null
            || !self::isNonNumericStringKeyOfIntKeyedArray($key_type, $array_type)
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new InvalidArrayOffset(
                'Cannot check offset ' . $key_type->getId() . ' in ' . $array_type->getId()
                    . ', which only has int keys',
                new CodeLocation($statements_analyzer, $args[0]->value),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * A non-numeric string literal is never a key of a list or of an array whose keys are all ints
     *
     * @psalm-pure
     */
    private static function isNonNumericStringKeyOfIntKeyedArray(Union $key_type, Union $array_type): bool
    {
        if (!$key_type->allStringLiterals()) {
            return false;
        }

        foreach ($key_type->getLiteralStrings() as $literal_string) {
            if (ArrayAnalyzer::getLiteralArrayKeyInt($literal_string->value) !== false) {
                return false;
            }
        }

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray && $atomic_type->is_list) {
                continue;
            }

            if (!$atomic_type instanceof TArray || !$atomic_type->type_params[0]->isInt()) {
                return false;
            }
        }

        return true;
    }
}
