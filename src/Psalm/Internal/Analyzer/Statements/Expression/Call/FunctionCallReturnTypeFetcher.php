<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use InvalidArgumentException;
use PhpParser;
use PhpParser\BuilderFactory;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ConcatAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\Base64Characters;
use Psalm\Internal\Codebase\CanonicalPaths;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\ConditionalTaintSinks;
use Psalm\Internal\Codebase\ConditionalTaintSources;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\DatabaseTaints;
use Psalm\Internal\Codebase\DecodingCalls;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\InternalTaintSourceMap;
use Psalm\Internal\Codebase\ReceiverPropertyTaints;
use Psalm\Internal\Codebase\ShellCommandTaints;
use Psalm\Internal\Codebase\StringContext;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\Codebase\TaintedCall;
use Psalm\Internal\Codebase\UrlHosts;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\PatternCharacters;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Internal\TypeVisitor\ContainsTemplateExpressionVisitor;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualFuncCall;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualPipeValue;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Node\VirtualArg;
use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AfterFunctionCallAnalysisEvent;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_filter;
use function array_key_first;
use function array_map;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_string;
use function max;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function range;
use function reset;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function strpos;
use function strrpos;
use function strspn;
use function strtolower;
use function substr;
use function trim;

use const PREG_SET_ORDER;

/**
 * @internal
 */
final class FunctionCallReturnTypeFetcher
{
    /** How many of the arguments a function-like passes to a closure the analysis doesn't know are followed */
    private const MAX_UNKNOWN_CLOSURE_ARGUMENTS = 5;

    private const FUNCTIONS_RETURNING_A_KEY = [
        'array_find_key',
        'array_key_first',
        'array_key_last',
        'array_rand',
        'array_search',
        'key',
    ];

    /**
     * @param non-empty-string $function_id
     */
    public static function fetch(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Name $function_name,
        string $function_id,
        bool $in_call_map,
        bool $is_stubbed,
        ?FunctionLikeStorage $function_storage,
        ?TCallable $callmap_callable,
        TemplateResult $template_result,
        Context $context,
    ): Union {
        $stmt_type = null;

        if ($stmt->isFirstClassCallable()) {
            $candidate_callable = CallableTypeComparator::getCallableFromAtomic(
                $codebase,
                Type::getAtomicStringFromLiteral($function_id),
                null,
                $statements_analyzer,
                $context,
                true,
            );

            if ($candidate_callable) {
                $stmt_type = new Union([self::getFirstClassCallable(
                    $codebase,
                    new TClosure(
                        $candidate_callable->params,
                        $candidate_callable->return_type,
                        $candidate_callable->purity,
                        callable_id: strtolower($function_id),
                    ),
                    $in_call_map && !$is_stubbed ? null : $function_storage,
                )]);
            } else {
                $stmt_type = Type::getClosure();
            }
        } elseif ($codebase->functions->return_type_provider->has($function_id)) {
            $stmt_type = $codebase->functions->return_type_provider->getReturnType(
                $statements_analyzer,
                $function_id,
                $stmt,
                $context,
                new CodeLocation($statements_analyzer, $function_name),
            );
        }

        // a return type provider only replaces the declared return type, not the declared exceptions
        if (!$in_call_map || $is_stubbed) {
            self::mergeThrownExceptions(
                $statements_analyzer,
                $codebase,
                $stmt,
                $function_storage,
                $template_result,
                $context,
            );
        }

        if (!$stmt_type) {
            if (!$in_call_map || ($is_stubbed && $function_storage?->return_type)) {
                if ($function_storage && $function_storage->template_types) {
                    self::fillBuiltinTemplates($codebase, $stmt, $function_storage, $template_result);
                }

                try {
                    if ($function_storage && $function_storage->return_type) {
                        $return_type = $function_storage->return_type;

                        if ($function_storage->template_types) {
                            $return_type = TypeExpander::expandUnion(
                                $codebase,
                                $return_type,
                                null,
                                null,
                                null,
                            );

                            $return_type = TemplateInferredTypeReplacer::replace(
                                ReturnTypeVariables::open(
                                    $statements_analyzer,
                                    $stmt,
                                    $function_storage,
                                    $return_type,
                                    $template_result,
                                ),
                                $template_result,
                                $codebase,
                            );
                        }

                        $return_type = TypeExpander::expandUnion(
                            $codebase,
                            $return_type,
                            null,
                            null,
                            null,
                            true,
                            false,
                            false,
                            true,
                        );

                        $return_type = TypeVariableTracker::resolveTypeVariables($return_type, $codebase);

                        $return_type_location = $function_storage->return_type_location;
                        $config = $codebase->config;

                        if ($config->eventDispatcher->after_function_checks !== []) {
                            $event = new AfterFunctionCallAnalysisEvent(
                                $stmt,
                                $function_id,
                                $context,
                                $statements_analyzer,
                                $codebase,
                                $return_type,
                                [],
                            );

                            $config->eventDispatcher->dispatchAfterFunctionCallAnalysis($event);
                            FileManipulationBuffer::add(
                                $statements_analyzer->getFilePath(),
                                $event->getFileReplacements(),
                            );
                        }

                        $return_type = $return_type->setByRef($function_storage->returns_by_ref);
                        $stmt_type = $return_type;

                        // only check the type locally if it's defined externally, reporting its issues at one call
                        if ($return_type_location &&
                            !$is_stubbed && // makes lookups or array_* functions quicker
                            !$config->isInProjectDirs($return_type_location->file_path)
                        ) {
                            $issue_group = IssueBuffer::setIssueGroup(
                                $return_type_location->file_path . ':' . $return_type_location->raw_file_start,
                            );

                            try {
                                /** @psalm-suppress UnusedMethodCall Actually generates issues */
                                $return_type->check(
                                    $statements_analyzer,
                                    new CodeLocation($statements_analyzer, $stmt),
                                    $statements_analyzer->getSuppressedIssues(),
                                    $context->phantom_classes,
                                    true,
                                    false,
                                    false,
                                    $context,
                                );
                            } finally {
                                IssueBuffer::setIssueGroup($issue_group);
                            }
                        }
                    }
                } catch (InvalidArgumentException) {
                    // this can happen when the function was defined in the Config startup script
                    $stmt_type = Type::getMixed();
                }
            } else {
                if (!$callmap_callable) {
                    throw new UnexpectedValueException('We should have a callmap callable here');
                }

                $stmt_type = self::getReturnTypeFromCallMap($codebase, $function_id, $callmap_callable);
            }
        }

        $stmt_type = TypeVariableTracker::resolveTypeVariables($stmt_type ?: Type::getMixed(), $codebase);

        // For a first-class callable (`foo(...)`) the value produced here is the closure
        // itself, not foo()'s return value. Attributing foo()'s return taint to the closure
        // would be wrong (e.g. it would make invoking the closure trip the variable-call sink,
        // and would leak the source/flow re-applied on invocation back onto the closure value).
        // The underlying function's taint behavior is re-dispatched onto the invocation's
        // return value in taintCallableReturnType() instead.
        if ($stmt->isFirstClassCallable()) {
            return $stmt_type;
        }

        // the rules of the builtins below are by lowercase name
        if ($in_call_map) {
            $function_id = strtolower($function_id);
        }

        $stmt_type = self::markReturnedArrayKeys($function_id, $stmt_type);

        if ($statements_analyzer->taint_flow_graph) {
            $stmt_type = self::taintBuiltinCall(
                $statements_analyzer,
                $stmt,
                $function_id,
                $function_storage,
                $callmap_callable,
                $stmt_type,
                $context,
            );
        }

        if (!$statements_analyzer->data_flow_graph || !$function_storage) {
            return UrlHosts::recordParseUrl(
                $statements_analyzer,
                $context,
                $stmt,
                $function_id,
                $stmt->getArgs(),
                $stmt_type,
            );
        }

        $return_node = self::taintReturnType(
            $statements_analyzer,
            $stmt,
            $function_id,
            $function_storage->cased_name ?? $function_id,
            $function_storage,
            $stmt_type,
            $template_result,
            $context,
        );

        self::analyzeProxyCalls($statements_analyzer, $stmt, $function_storage, $return_node, $context);

        // the host of a URL, which a list of hosts can fix, and the canonical path realpath() returns
        return CanonicalPaths::recordRealpath(
            $statements_analyzer,
            $stmt,
            $function_id,
            UrlHosts::recordParseUrl(
                $statements_analyzer,
                $context,
                $stmt,
                $function_id,
                $stmt->getArgs(),
                $stmt_type,
            ),
        );
    }

    /**
     * The taints that builtins without a storage, or whose effect a stub can't declare, give the call
     *
     * @param non-empty-string $function_id
     */
    private static function taintBuiltinCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        ?FunctionLikeStorage $function_storage,
        ?TCallable $callmap_callable,
        Union $stmt_type,
        Context $context,
    ): Union {
        self::taintPhpInputSource(
            $statements_analyzer,
            $stmt,
            $function_id,
            $stmt_type,
            $context,
        );
        $stmt_type = OutputStreamTaintAnalyzer::taintOpenedStream(
            $statements_analyzer,
            $function_id,
            $stmt->getArgs(),
            $stmt_type,
            new CodeLocation($statements_analyzer, $stmt),
        );
        OutputStreamTaintAnalyzer::taintFunctionWrite($statements_analyzer, $function_id, $stmt->getArgs());
        self::taintInternalSource(
            $statements_analyzer,
            $stmt,
            $function_id,
            $stmt_type,
            $context,
        );

        if (!$function_storage && $callmap_callable) {
            self::taintInternalFlows(
                $statements_analyzer,
                $stmt,
                $function_id,
                $callmap_callable,
                $stmt_type,
                $context,
            );

            // the keyed stores of a builtin without storage, like those of an extension not loaded
            $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
            $store_storage = new FunctionStorage();
            $store_storage->setParams($callmap_callable->params ?? []);
            if ($taint_flow_graph && InternalCallMapHandler::addTaintStoreFlows($store_storage, $function_id)) {
                $stmt_type = TaintStore::taintCall(
                    $statements_analyzer,
                    $taint_flow_graph,
                    $store_storage,
                    $stmt->getArgs(),
                    new CodeLocation($statements_analyzer, $stmt),
                    $stmt_type,
                );
            }

            if ($taint_flow_graph) {
                $stmt_type = DatabaseTaints::taintCall(
                    $statements_analyzer,
                    $taint_flow_graph,
                    DatabaseTaints::getSpecs($function_id, null),
                    $store_storage,
                    $stmt->getArgs(),
                    new CodeLocation($statements_analyzer, $stmt),
                    $stmt_type,
                    $context,
                );
            }
        }

        return $stmt_type;
    }

    private static function fillBuiltinTemplates(
        Codebase $codebase,
        PhpParser\Node\Expr\FuncCall $stmt,
        FunctionLikeStorage $function_storage,
        TemplateResult $template_result,
    ): void {
        foreach ($function_storage->template_types ?? [] as $template_name => $type_map) {
            if (isset($template_result->lower_bounds[$template_name])) {
                continue;
            }

            $type = match ($template_name) {
                'TFunctionArgCount' => Type::getInt(
                    false,
                    FunctionCallAnalyzer::getFuncNumArgs($stmt->getArgs(), $function_storage->params)
                        ?? count($stmt->getArgs()),
                ),
                'TPhpMajorVersion' => Type::getInt(false, $codebase->getMajorAnalysisPhpVersion()),
                'TPhpVersionId' => Type::getInt(false, $codebase->analysis_php_version_id),
                default => Type::getNever(),
            };

            $template_result->lower_bounds[$template_name] = [
                array_key_first($type_map) => [new TemplateBound($type)],
            ];
        }
    }

    private static function mergeThrownExceptions(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\FuncCall $stmt,
        ?FunctionLikeStorage $function_storage,
        TemplateResult $template_result,
        Context $context,
    ): void {
        if ($stmt->isFirstClassCallable()
            || !$function_storage
            || $context->isSuppressingExceptions($statements_analyzer)
        ) {
            return;
        }

        $code_location = new CodeLocation($statements_analyzer, $stmt);
        $context->mergeFunctionExceptions($function_storage, $code_location, $codebase);
        CallAnalyzer::bindThrownTemplates(
            $statements_analyzer,
            $context,
            $function_storage,
            $code_location,
            $template_result,
            $codebase,
        );
    }

    /**
     * @psalm-pure
     */
    private static function markReturnedArrayKeys(string $function_id, Union $stmt_type): Union
    {
        if (in_array($function_id, self::FUNCTIONS_RETURNING_A_KEY, true)) {
            $stmt_type = ArrayAnalyzer::getReadKeyType($stmt_type);
        }

        if ($function_id !== 'array_keys' && $function_id !== 'array_rand') {
            return $stmt_type;
        }

        $atomic_types = [];

        foreach ($stmt_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArray) {
                $atomic_type = $atomic_type->setTypeParams([
                    $atomic_type->type_params[0],
                    ArrayAnalyzer::getReadKeyType($atomic_type->type_params[1]),
                ]);
            } elseif ($atomic_type instanceof TKeyedArray) {
                $atomic_type = TKeyedArray::make(
                    array_map(ArrayAnalyzer::getReadKeyType(...), $atomic_type->properties),
                    $atomic_type->class_strings,
                    $atomic_type->fallback_params === null
                        ? null
                        : [
                            $atomic_type->fallback_params[0],
                            ArrayAnalyzer::getReadKeyType($atomic_type->fallback_params[1]),
                        ],
                    $atomic_type->is_list,
                    $atomic_type->from_docblock,
                );
            }

            $atomic_types[] = $atomic_type;
        }

        return $stmt_type->setTypes($atomic_types);
    }

    /**
     * explode() returns at least two parts of a string that was found to contain the separator, unless its limit
     * leaves some out
     */
    public static function getExplodedType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        Union $stmt_type,
        Context $context,
    ): Union {
        $args = ArgumentsAnalyzer::getCallMapArgs('explode', $stmt->getArgs());

        if (!isset($args[0], $args[1]) || array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)) {
            return $stmt_type;
        }

        $string_type = $statements_analyzer->node_data->getType($args[1]->value);

        // an object may be cast to another string each time
        if ($string_type === null || !$string_type->isString()) {
            return $stmt_type;
        }

        if (isset($args[2])) {
            $limit_type = $statements_analyzer->node_data->getType($args[2]->value);

            foreach ($limit_type?->getAtomicTypes() ?? [null] as $limit) {
                if (!($limit instanceof TLiteralInt && $limit->value >= 2)
                    && !($limit instanceof TIntRange && $limit->min_bound >= 2)
                ) {
                    return $stmt_type;
                }
            }
        }

        $fq_class_name = $statements_analyzer->getFQCLN();
        $string_id = ExpressionIdentifier::getExtendedVarId($args[1]->value, $fq_class_name, $statements_analyzer);
        $comparand = ExpressionIdentifier::getContainedComparand(
            $args[0]->value,
            $fq_class_name,
            $statements_analyzer,
        );

        if ($string_id === null || $comparand === null || !$context->containsNeedle($string_id, $comparand)) {
            return $stmt_type;
        }

        $atomic_types = [];

        foreach ($stmt_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray && $atomic_type->is_list) {
                $second_part = $atomic_type->properties[1] ?? $atomic_type->fallback_params[1] ?? null;

                if ($second_part !== null && isset($atomic_type->properties[0])) {
                    $atomic_type = $atomic_type->setProperties([
                        0 => $atomic_type->properties[0]->setPossiblyUndefined(false),
                        1 => $second_part->setPossiblyUndefined(false),
                    ] + $atomic_type->properties);
                }
            }

            $atomic_types[] = $atomic_type;
        }

        return $stmt_type->setTypes($atomic_types);
    }

    // functions whose false return stays reported with ignoreInternalFunctionFalseReturn
    private const ALWAYS_FALSABLE_FUNCTIONS = [
        'mb_strpos' => true,
        'mb_strrpos' => true,
        'mb_stripos' => true,
        'mb_strripos' => true,
        'strrpos' => true,
        'strripos' => true,
    ];

    // functions that return false almost only for an argument that makes no sense: the code can check that false,
    // and it is never reported when it doesn't
    private const RARELY_FALSE_FUNCTIONS = [
        'collator_compare' => true,
        'collator_get_locale' => true,
        'collator_get_sort_key' => true,
        'getrusage' => true,
        'idate' => true,
        'image_type_to_extension' => true,
        'intlcal_get_actual_maximum' => true,
        'intlcal_get_actual_minimum' => true,
        'intltz_count_equivalent_ids' => true,
        'intltz_get_equivalent_id' => true,
        'locale_get_display_language' => true,
        'locale_get_display_name' => true,
        'locale_get_display_region' => true,
        'locale_get_display_script' => true,
        'locale_get_display_variant' => true,
        'mhash' => true,
        'numfmt_get_locale' => true,
        'pspell_suggest' => true,
        'resourcebundle_locales' => true,
        'swoole_timer_after' => true,
        'swoole_timer_tick' => true,
        'tidy_get_opt_doc' => true,
        'tidy_parse_string' => true,
        'tidy_repair_string' => true,
        'xml_parse_into_struct' => true,
    ];

    /**
     * @psalm-capabilities read-props
     */
    private static function getReturnTypeFromCallMap(
        Codebase $codebase,
        string $function_id,
        TCallable $callmap_callable,
    ): Union {
        $stmt_type = $callmap_callable->return_type ?: Type::getMixed();
        $function_id = strtolower($function_id);

        if (!isset(self::ALWAYS_FALSABLE_FUNCTIONS[$function_id])
            && $stmt_type->isFalsable()
            && ($codebase->config->ignore_internal_falsable_issues
                || isset(self::RARELY_FALSE_FUNCTIONS[$function_id]))
        ) {
            $stmt_type = $stmt_type->setProperties(['ignore_falsable_issues' => true]);
        }

        return $stmt_type;
    }

    /**
     * Re-dispatches the underlying function's taint behavior when a callable value is
     * invoked (e.g. a first-class callable `$f = file_get_contents(...); $f('php://input');`,
     * or `$f = fgets(...); $f(STDIN);`).
     *
     * The regular named-call wiring is skipped for callable-valued invocations because the
     * call target is an expression rather than a {@see PhpParser\Node\Name}, so none of the
     * underlying function's taint behavior is applied. This re-creates it generically for the
     * underlying function id:
     *  - the return value receives taint sources (@psalm-taint-source, and the conditional
     *    php://input source), argument-to-return flows (@psalm-flow) and the implicit
     *    param->return flow of an analyzed function body;
     *  - each argument is connected to the function's per-parameter node, which feeds an
     *    analyzed body and registers any @psalm-taint-sink parameters as sinks.
     *
     * @param non-empty-lowercase-string $callable_id
     */
    public static function taintCallableReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr $real_stmt,
        string $callable_id,
        Context $context,
    ): void {
        if ($stmt->isFirstClassCallable()) {
            return;
        }

        if (!$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            return;
        }

        $stmt_type = $statements_analyzer->node_data->getType($real_stmt);

        if ($stmt_type === null) {
            return;
        }

        // callmap-only conditional source (fopen/file_get_contents('php://input'))
        self::taintPhpInputSource(
            $statements_analyzer,
            $stmt,
            $callable_id,
            $stmt_type,
            $context,
        );
        // callmap-only conditional sinks (writes to fopen('php://output'))
        $stmt_type = OutputStreamTaintAnalyzer::taintOpenedStream(
            $statements_analyzer,
            $callable_id,
            $stmt->getArgs(),
            $stmt_type,
            new CodeLocation($statements_analyzer, $stmt),
        );
        OutputStreamTaintAnalyzer::taintFunctionWrite($statements_analyzer, $callable_id, $stmt->getArgs());
        // callmap-only unconditional sources (socket_read(), curl_exec(), ...)
        self::taintInternalSource(
            $statements_analyzer,
            $stmt,
            $callable_id,
            $stmt_type,
            $context,
        );

        // Re-apply the declared taint behavior of the underlying function. When the call
        // target is an expression (a callable value) rather than a Node\Name, the regular
        // named-call wiring is skipped, so nothing connects the return value to the
        // function's taint sources / return flows, and nothing connects the arguments to the
        // function's argument sinks. Re-create those connections generically here.
        $target = self::getCallableTarget($statements_analyzer, $callable_id);

        self::taintBuiltinCallableSinks($statements_analyzer, $graph, $stmt, $callable_id, $target[0] ?? null);
        self::taintCallableShellCommand($statements_analyzer, $graph, $stmt, $callable_id, $target[0] ?? null);

        if ($target === null) {
            // a closure: what its body returns (which a return type it declares doesn't hold), from what its
            // parameters are given
            $closure_storage = self::getClosureStorage($statements_analyzer, $callable_id);

            if ($closure_storage !== null) {
                $closure_return_node = DataFlowNode::getForMethodReturn($callable_id, $closure_storage);
                $graph->addNode($closure_return_node);
                $stmt_type = $stmt_type->addParentNodes([$closure_return_node->id => $closure_return_node]);

                self::taintCallableParams(
                    $statements_analyzer,
                    $graph,
                    $callable_id,
                    $closure_storage,
                    $stmt->getArgs(),
                    null,
                );
                ConditionalTaintSinks::taintCall(
                    $statements_analyzer,
                    $graph,
                    $closure_storage,
                    $stmt->getArgs(),
                    $callable_id,
                    new CodeLocation($statements_analyzer, $stmt),
                );
                self::taintCallableByRefParams(
                    $statements_analyzer,
                    $graph,
                    $context,
                    $callable_id,
                    $closure_storage,
                    $stmt->getArgs(),
                    null,
                );
            }

            $statements_analyzer->node_data->setType($real_stmt, $stmt_type);

            return;
        }

        [$storage, $target_id] = $target;

        $args = $stmt->getArgs();

        $node_location = new CodeLocation($statements_analyzer, $stmt);

        $specialization_location = TaintFlowGraph::isCallSpecialized(
            $graph,
            $statements_analyzer->codebase,
            $storage,
            $node_location,
        ) ? $node_location : null;

        if ($specialization_location !== null) {
            self::taintCallableReceiver($statements_analyzer, $graph, $stmt, $callable_id, $storage, $node_location);
        }

        // Return value: taint sources (@psalm-taint-source), argument-to-return flows
        // (@psalm-flow), and the implicit param->return flow of an analyzed function body.
        // The body links its per-argument entry nodes (getForMethodArgument) to this return
        // node, so wiring the actual arguments to those entry nodes below completes the flow.
        $return_node = DataFlowNode::getForMethodReturn(
            $target_id,
            $storage,
            $specialization_location,
        );
        $graph->addNode($return_node);

        $method_id = $storage instanceof MethodStorage ? MethodIdentifier::wrap($callable_id) : null;

        [$added_taints, $removed_taints] = self::addCallResultNode(
            $statements_analyzer,
            $graph,
            $graph,
            $stmt,
            $target_id,
            $target_id,
            $storage,
            ConditionalTaintSinks::getTemplateResult(
                $storage,
                ConditionalTaintSources::getTypesByParam($statements_analyzer, $storage, $args),
            ),
            $context,
            $node_location,
            $specialization_location,
            $return_node,
            $stmt_type,
        );
        $removed_taints |= $storage->removed_taints;

        self::taintUsingCallableStorage(
            $statements_analyzer->codebase,
            $callable_id,
            $storage,
            $graph,
            $return_node,
        );

        // @psalm-flow: connect the actual argument nodes directly to the return. The
        // per-function argument nodes taintUsingFlows() relies on are not created for a
        // callable-valued invocation, so wire the arguments to the return here.
        $restored_taints = self::getRestoredTaints($target_id, $args);
        foreach ($storage->return_source_params as $i => $path_type) {
            foreach (self::callableArgIndices($storage->params, $args, $i) as $arg_index) {
                $arg_type = $statements_analyzer->node_data->getType($args[$arg_index]->value);

                if ($arg_type === null) {
                    continue;
                }

                foreach ($arg_type->parent_nodes as $parent_node) {
                    self::addReturnFlow(
                        $storage,
                        $graph,
                        $target_id,
                        $i,
                        $parent_node,
                        $path_type,
                        $return_node,
                        $statements_analyzer->codebase->getInputTaints(),
                        $removed_taints,
                        $added_taints,
                        restored_taints: $restored_taints,
                    );
                }
            }
        }

        self::taintUsingCallableFlows(
            $statements_analyzer->codebase,
            $storage,
            $graph,
            $target_id,
            null,
            $specialization_location,
            $return_node,
            $removed_taints,
            $added_taints,
        );

        self::taintCallableParams(
            $statements_analyzer,
            $graph,
            $target_id,
            $storage,
            $args,
            $specialization_location,
        );

        $stmt_type = self::taintDeclaredEffects(
            $statements_analyzer,
            $graph,
            $storage,
            $args,
            $target_id,
            $method_id,
            $node_location,
            $specialization_location,
            $stmt_type,
            $context,
        );

        self::taintCallableByRefParams(
            $statements_analyzer,
            $graph,
            $context,
            $target_id,
            $storage,
            $args,
            $specialization_location,
        );

        $statements_analyzer->node_data->setType($real_stmt, $stmt_type);
    }

    /**
     * The sinks of the parameters of a builtin no stub declares (see dictionaries/InternalTaintSinkMap.php): the others
     * are those of the parameters of its storage (see taintCallableParams())
     */
    private static function taintBuiltinCallableSinks(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $callable_id,
        ?FunctionLikeStorage $storage,
    ): void {
        if (!InternalCallMapHandler::inCallMap($callable_id)) {
            return;
        }

        $params = InternalCallMapHandler::getCallableFromCallMapById(
            $statements_analyzer->codebase,
            $callable_id,
            $stmt->getArgs(),
            $statements_analyzer->node_data,
        )->params ?? [];

        foreach ($params as $i => $param) {
            if ($param->sinks === 0 || ($storage->params[$i] ?? null)?->location !== null) {
                continue;
            }

            foreach (self::callableArgIndices($params, $stmt->getArgs(), $i) as $arg_index) {
                $arg = $stmt->getArgs()[$arg_index]->value;
                $sink_node = DataFlowNode::getForAssignment(
                    'call to ' . $callable_id . '#' . ($i + 1),
                    new CodeLocation($statements_analyzer, $arg),
                )->setTaints($param->sinks);
                $graph->addSink($sink_node);

                foreach ($statements_analyzer->node_data->getType($arg)->parent_nodes ?? [] as $parent_node) {
                    $graph->addPath($parent_node, $sink_node, 'arg');
                }
            }
        }
    }

    /**
     * The command given to a callable that runs one (see ShellCommandTaints)
     */
    private static function taintCallableShellCommand(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $callable_id,
        ?FunctionLikeStorage $storage,
    ): void {
        if (!ShellCommandTaints::runsCommand($callable_id)) {
            return;
        }

        $args = $stmt->getArgs();
        $params = $storage->params ?? InternalCallMapHandler::getCallablesFromCallMap($callable_id)[0]->params ?? [];

        foreach ($params as $i => $param) {
            foreach (self::callableArgIndices($params, $args, $i) as $arg_index) {
                $arg = $args[$arg_index];
                $arg_type = $statements_analyzer->node_data->getType($arg->value) ?? Type::getMixed();

                foreach ($arg_type->parent_nodes as $parent_node) {
                    ShellCommandTaints::addArgumentSink(
                        $graph,
                        $callable_id,
                        $param,
                        $arg_type,
                        $parent_node,
                        new CodeLocation($statements_analyzer, $arg->value),
                        $arg->unpack,
                    );
                }
            }
        }
    }

    /**
     * The object a closure of a method holds (see MethodCallReturnTypeFetcher::fetch()), which the body of a method
     * that takes its own `$this` (see FunctionLikeAnalyzer) is called on
     */
    private static function taintCallableReceiver(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $callable_id,
        FunctionLikeStorage $storage,
        CodeLocation $call_location,
    ): void {
        if (!$storage instanceof MethodStorage
            || !$storage->specialize_call
            || $storage->is_static
            || $storage->location === null
            || !$stmt->name instanceof PhpParser\Node\Expr
            || !($callable_type = $statements_analyzer->node_data->getType($stmt->name))
            || !$callable_type->parent_nodes
        ) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $method_id = MethodIdentifier::wrap($callable_id);
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null) {
            return;
        }

        $this_node = MethodCallReturnTypeFetcher::getThisInNode(
            $statements_analyzer,
            $method_id,
            $declaring_method_id,
            $storage->location,
            DataFlowNode::getSpecializationKey($call_location),
        );

        $graph->addNode($this_node);

        foreach ($callable_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $this_node, '=');
        }
    }

    /**
     * A call of a callable parameter of the function-like analysed, which may be any callable: it gives what the
     * callables passed to the parameter return, and passes its arguments to their parameters (see
     * taintCallablePassedToParam()).
     *
     * @return list<DataFlowNode> the nodes of the parameters the callee may hold the value of
     */
    public static function taintCallableParamCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr $real_stmt,
        Context $context,
    ): array {
        if ($stmt->isFirstClassCallable()
            || !$stmt->name instanceof PhpParser\Node\Expr\Variable
            || !is_string($stmt->name->name)
            || !($graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
        ) {
            return [];
        }

        $source = $statements_analyzer->getSource();

        if ($source instanceof MethodAnalyzer) {
            // the body of a method of a trait is analyzed as one of the class using it
            $method_id = FunctionLikeAnalyzer::getCasedBodyMethodId(
                $statements_analyzer->codebase,
                $source->getMethodId($context->self),
            );
        } elseif ($source instanceof FunctionAnalyzer || $source instanceof ClosureAnalyzer) {
            $method_id = $source->getCorrectlyCasedMethodId();
        } else {
            return [];
        }

        $var_id = '$' . $stmt->name->name;
        $var_type = $context->vars_in_scope[$var_id] ?? null;

        if ($var_type === null) {
            return [];
        }

        $storage = $source->getStorage();
        $param_nodes = [];

        foreach ($storage->params as $offset => $param) {
            if ($param->name !== $stmt->name->name || $param->location === null) {
                continue;
            }

            // the variable may hold what the parameter was given
            $param_node = DataFlowNode::getForAssignment($var_id, $param->location);
            if (!DataFlowNode::mayHoldValueOf($var_type->parent_nodes, $param_node)) {
                continue;
            }

            $param_nodes[] = $param_node;

            $return_node = DataFlowNode::getForCallableParamReturn($method_id, $offset, $storage);
            $graph->addNode($return_node);

            $stmt_type = $statements_analyzer->node_data->getType($real_stmt);

            if ($stmt_type !== null) {
                $statements_analyzer->node_data->setType(
                    $real_stmt,
                    $stmt_type->addParentNodes([$return_node->id => $return_node]),
                );
            }

            foreach ($stmt->getArgs() as $argument_offset => $arg) {
                $arg_type = $statements_analyzer->node_data->getType($arg->value);

                if ($arg_type === null || !$arg_type->parent_nodes) {
                    continue;
                }

                $argument_node = DataFlowNode::getForCallableParamArgument(
                    $method_id,
                    $offset,
                    $argument_offset,
                    $storage,
                );
                $graph->addNode($argument_node);

                foreach ($arg_type->parent_nodes as $parent_node) {
                    $graph->addPath($parent_node, $argument_node, 'arg');
                }
            }
        }

        return $param_nodes;
    }

    /**
     * Records what a call passes to the closures its callee may hold, which the graph follows once it is built (see
     * TaintFlowGraph::linkClosureCalls())
     *
     * @param list<DataFlowNode> $param_nodes the parameters of the function-like analysed the callee may hold: what is
     *                                        passed to the callables they are given is known where they are given
     * @param bool $calls_known whether some of what the callee may be is known, and given the arguments already
     */
    public static function taintUnknownClosureParams(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        array $param_nodes,
        bool $calls_known,
    ): void {
        if ($stmt->isFirstClassCallable()
            || !$stmt->name instanceof PhpParser\Node\Expr
            || !($graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
        ) {
            return;
        }

        $callee_type = $statements_analyzer->node_data->getType($stmt->name);

        if ($callee_type === null || ($calls_known && !self::mayBeUnknownCallable($callee_type))) {
            return;
        }

        $callee_nodes = array_filter(
            $callee_type->parent_nodes,
            static fn(DataFlowNode $callee_node): bool => !array_any(
                $param_nodes,
                static fn(DataFlowNode $param_node): bool => DataFlowNode::mayHoldValueOf(
                    [$callee_node->id => $callee_node],
                    $param_node,
                ),
            ),
        );

        if ($callee_nodes === []) {
            return;
        }

        foreach ($stmt->getArgs() as $argument_offset => $arg) {
            $arg_type = $statements_analyzer->node_data->getType($arg->value);

            if ($arg_type === null || !$arg_type->parent_nodes) {
                continue;
            }

            $argument_node = DataFlowNode::getForAssignment(
                'argument of a closure',
                new CodeLocation($statements_analyzer, $arg->value),
            );
            $graph->addNode($argument_node);

            foreach ($arg_type->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $argument_node, $arg->unpack ? 'arrayvalue-fetch' : 'arg');
            }

            $graph->addClosureCallArgument(
                $argument_node,
                $arg->unpack ? -1 - $argument_offset : $arg->name->name ?? $argument_offset,
                $callee_nodes,
            );
        }
    }

    /**
     * Whether the callee may be a closure or a callable the analysis doesn't know the target of
     *
     * @psalm-pure
     */
    public static function mayBeUnknownCallable(Union $callee_type): bool
    {
        return array_any(
            $callee_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => ($atomic instanceof TClosure || $atomic instanceof TCallable)
                && $atomic->callable_id === null,
        );
    }

    /**
     * Whether the closure of the callable holds the object its method is called on (see
     * MethodCallReturnTypeFetcher::getClosureOfCall())
     *
     * @param non-empty-lowercase-string $callable_id
     */
    public static function isMethodHeldWithItsObject(
        StatementsAnalyzer $statements_analyzer,
        string $callable_id,
    ): bool {
        $storage = self::getCallableTarget($statements_analyzer, $callable_id)[0] ?? null;

        return $storage instanceof MethodStorage && $storage->specialize_call && !$storage->is_static;
    }

    /**
     * A callable passed to a parameter of a function-like: the calls of the parameter in its body give what the
     * callable returns, and what they pass flows into its parameters (see taintCallableParamCall()). The callables
     * are those $input_type holds: closures and typed callables, and, given to a parameter that takes callables,
     * callable strings and arrays, invokable objects, and the callables an array of them holds.
     *
     * When the calls of the callable are specialized, those of the parameter are a call of its own, specialized where
     * it is passed: its unspecialized nodes belong to its body, which all of its calls share, and an edge out of its
     * unspecialized return node would keep what the body returns from leaving through the calls specialized at their
     * own call sites.
     *
     * @param ?list<array{DataFlowNode, string}> $argument_source_nodes what the callables are called with and the types
     *                                                              of its paths, for a builtin without storage, whose
     *                                                              arguments have no nodes of a parameter
     */
    public static function taintCallablePassedToParam(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        string $cased_method_id,
        int $param_offset,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location,
        Union $input_type,
        CodeLocation $callable_location,
        ?array $argument_source_nodes = null,
    ): void {
        $param_type = isset($storage->params[$param_offset]) ? $storage->params[$param_offset]->type : null;

        foreach ($input_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TClosure || $atomic instanceof TCallable) {
                $return_node = DataFlowNode::getForCallableParamReturn(
                    $cased_method_id,
                    $param_offset,
                    $storage,
                    $specialization_location,
                );
                $graph->addNode($return_node);

                foreach ($atomic->return_type->parent_nodes ?? [] as $parent_node) {
                    $graph->addPath($parent_node, $return_node, 'callable-return');
                }

                $callable_ids = $atomic->callable_id === null ? [] : [$atomic->callable_id];

                if ($callable_ids === [] && $input_type->parent_nodes !== []) {
                    self::taintUnknownClosurePassedToParam(
                        $graph,
                        $cased_method_id,
                        $param_offset,
                        $storage,
                        $specialization_location,
                        $input_type->parent_nodes,
                        $argument_source_nodes,
                    );
                }
            } else {
                $callable_ids = self::getCallableIds($statements_analyzer->codebase, $atomic, $param_type);
            }

            foreach ($callable_ids as $callable_id) {
                self::taintCallableIdPassedToParam(
                    $statements_analyzer,
                    $graph,
                    $cased_method_id,
                    $param_offset,
                    $storage,
                    $specialization_location,
                    $callable_id,
                    $callable_location,
                    $argument_source_nodes,
                );
            }
        }
    }

    /**
     * A closure the analysis doesn't know passed to a parameter of a function-like: what the function-like passes it
     * flows into the parameters of the closures $closure_nodes may hold (see TaintFlowGraph::linkClosureCalls())
     *
     * @param array<string, DataFlowNode> $closure_nodes
     * @param ?list<array{DataFlowNode, string}> $argument_source_nodes see taintCallablePassedToParam()
     */
    private static function taintUnknownClosurePassedToParam(
        TaintFlowGraph $graph,
        string $cased_method_id,
        int $param_offset,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location,
        array $closure_nodes,
        ?array $argument_source_nodes,
    ): void {
        $argument_source_nodes ??= self::getCallableArgumentSourceNodes(
            $graph,
            $cased_method_id,
            $param_offset,
            $storage,
            $specialization_location,
        );

        for ($i = 0; $i < self::MAX_UNKNOWN_CLOSURE_ARGUMENTS; $i++) {
            $argument_node = DataFlowNode::getForCallableParamArgument(
                $cased_method_id,
                $param_offset,
                $i,
                $storage,
                $specialization_location,
            );
            $graph->addNode($argument_node);

            foreach ($argument_source_nodes as [$source_node, $path_type]) {
                $graph->addPath(
                    $source_node,
                    $argument_node,
                    $path_type,
                    0,
                    0,
                    0,
                    self::getTaintsRestoredByCallableFlows($cased_method_id),
                );
            }

            if ($specialization_location !== null) {
                // a node of the body the call is in, which an argument may leave through the calls of that body
                $passed_node = DataFlowNode::getForAssignment(
                    'argument #' . ($i + 1) . ' of the closure given to ' . $cased_method_id . '#'
                        . ($param_offset + 1),
                    $specialization_location,
                );
                $graph->addNode($passed_node);
                $graph->addPath($argument_node, $passed_node, 'arg');
                $argument_node = $passed_node;
            }

            $graph->addClosureCallArgument($argument_node, $i, $closure_nodes);
        }
    }

    /**
     * The callables $callables holds, called at $location with what is in $value_node: what they return
     *
     * @return array<string, DataFlowNode>
     */
    public static function taintCallablesGiven(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        string $id,
        Union $callables,
        DataFlowNode $value_node,
        CodeLocation $location,
    ): array {
        // a function with a parameter for the callable and one for the value, of this call alone
        $storage = new FunctionStorage();
        $storage->setParams([
            new FunctionLikeParameter('callback', false, new Union([new TCallable()])),
            new FunctionLikeParameter('value', false),
        ]);
        $storage->callable_param_argument_sources = [0 => [1 => '=']];
        $id = strtolower($id) . ' ' . $location->getHash();

        $argument_node = DataFlowNode::getForMethodArgument($id, 1, $storage);
        $graph->addNode($argument_node);
        $graph->addPath($value_node, $argument_node, 'arg');

        self::taintCallablePassedToParam(
            $statements_analyzer,
            $graph,
            $id,
            0,
            $storage,
            null,
            $callables,
            $location,
        );

        $return_node = DataFlowNode::getForCallableParamReturn($id, 0, $storage);

        return [$return_node->id => $return_node];
    }

    /**
     * @param non-empty-lowercase-string $callable_id
     * @param ?list<array{DataFlowNode, string}> $argument_source_nodes see taintCallablePassedToParam()
     */
    private static function taintCallableIdPassedToParam(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        string $cased_method_id,
        int $param_offset,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location,
        string $callable_id,
        CodeLocation $callable_location,
        ?array $argument_source_nodes = null,
    ): void {
        $return_node = DataFlowNode::getForCallableParamReturn(
            $cased_method_id,
            $param_offset,
            $storage,
            $specialization_location,
        );
        $graph->addNode($return_node);

        $target = self::getCallableTarget($statements_analyzer, $callable_id);
        $callable_return_node = null;
        $callable_specialization_location = null;

        if ($target !== null) {
            [$callable_storage, $target_id] = $target;
        }

        if ($target !== null && $callable_storage instanceof MethodStorage) {
            $callable_specialization_location = TaintFlowGraph::isCallSpecialized(
                $graph,
                $statements_analyzer->codebase,
                $callable_storage,
                $callable_location,
            ) ? $callable_location : null;

            $callable_return_node = DataFlowNode::getForMethodReturn(
                $target_id,
                $callable_storage,
                $callable_specialization_location,
            );
            $graph->addNode($callable_return_node);
            self::taintUsingCallableStorage(
                $statements_analyzer->codebase,
                $callable_id,
                $callable_storage,
                $graph,
                $callable_return_node,
            );
            $graph->addPath($callable_return_node, $return_node, 'callable-return');
        } elseif ($target === null) {
            $target_id = $callable_id;

            $callable_storage = self::getClosureStorage($statements_analyzer, $callable_id);

            if ($callable_storage === null) {
                return;
            }

            // what the body of the closure returns, which a return type it declares doesn't hold
            $callable_return_node = DataFlowNode::getForMethodReturn($callable_id, $callable_storage);
            $graph->addNode($callable_return_node);
            $graph->addPath($callable_return_node, $return_node, 'callable-return');
        }

        // what the function-like passes them, as its body doesn't say: `@psalm-flow ($subject) -> $callback()`
        $argument_source_nodes ??= self::getCallableArgumentSourceNodes(
            $graph,
            $cased_method_id,
            $param_offset,
            $storage,
            $specialization_location,
        );

        // a function named as a callable, `strtoupper(...)` or 'system', is called as PHP code calls it: its
        // parameters are sinks, and it returns what its body, its `@psalm-flow` and its escapes give (see TaintedCall)
        $is_wired = $target !== null && !$callable_storage instanceof MethodStorage;
        $wired_param_nodes = [];
        $closure_params = [];

        foreach ($callable_storage->params as $i => $param) {
            if (!$is_wired && $param->location === null && $param->sinks === 0) {
                continue;
            }

            $argument_node = DataFlowNode::getForCallableParamArgument(
                $cased_method_id,
                $param_offset,
                $i,
                $storage,
                $specialization_location,
            );
            $graph->addNode($argument_node);

            if ($is_wired) {
                $param_node = DataFlowNode::getForAssignment(
                    'callable ' . $callable_id . '#' . ($i + 1),
                    $callable_location,
                );
                $graph->addNode($param_node);
                $wired_param_nodes[] = [$param_node];
            } elseif ($param->location === null) {
                // a builtin method no stub declares has no body: its parameters are only sinks (see
                // InternalTaintSinkMap.php)
                $param_node = DataFlowNode::getForAssignment(
                    'call to ' . $callable_id . '#' . ($i + 1),
                    $callable_location,
                )->setTaints($param->sinks);
                $graph->addSink($param_node);
            } else {
                $param_node = DataFlowNode::getForMethodArgument(
                    $target_id,
                    $i,
                    $callable_storage,
                    $callable_specialization_location,
                );
                $graph->addNode($param_node);

                self::addParamSinks($graph, $param, $param_node);

                ShellCommandTaints::addArgumentSink(
                    $graph,
                    $target_id,
                    $param,
                    Type::getMixed(),
                    $param_node,
                    $callable_location,
                    false,
                );
            }

            $graph->addPath($argument_node, $param_node, 'arg');
            $closure_params[$i] = [$param_node->id, $param->name, $param->is_variadic];

            foreach ($argument_source_nodes as [$source_node, $path_type]) {
                $graph->addPath(
                    $source_node,
                    $argument_node,
                    $path_type,
                    0,
                    0,
                    0,
                    self::getTaintsRestoredByCallableFlows($cased_method_id),
                );
            }
        }

        if ($is_wired) {
            $callable_return_node = TaintedCall::wire(
                $statements_analyzer->codebase,
                $graph,
                $target_id,
                $callable_storage,
                $wired_param_nodes,
                [],
                $callable_location,
            );
            $graph->addPath($callable_return_node, $return_node, 'callable-return');
        }

        // a function or a method named as a callable, `system(...)` or 'system', may be kept, in a property or
        // elsewhere, and called later without knowing which it is (see TaintFlowGraph::linkClosureCalls()): a closure
        // created where it is passed, as a `function () {}` is where it is written (see ClosureAnalyzer)
        if ($target !== null && $callable_return_node !== null) {
            $closure_node = DataFlowNode::getForAssignment('callable ' . $callable_id, $callable_location);
            $graph->addNode($closure_node);

            if ($closure_params !== []) {
                $graph->addClosureParams($closure_node, $closure_params);
            }
            $graph->addPath($callable_return_node, $closure_node, 'closure', 0, TaintKind::INPUT_CALLABLE);

            $passed_node = DataFlowNode::getForMethodArgument(
                $cased_method_id,
                $param_offset,
                $storage,
                $specialization_location,
            );
            $graph->addNode($passed_node);
            $graph->addPath($closure_node, $passed_node, 'arg');
        }
    }

    /**
     * The nodes of what a function-like calls the callables given to the parameter at $param_offset with, and the
     * types of their paths: what is given to its parameters, `@psalm-flow ($subject) -> $callback()`, and what the
     * callables given to its parameters return, `@psalm-flow ($callback()) -> $callback()`
     *
     * @return list<array{DataFlowNode, string}>
     */
    private static function getCallableArgumentSourceNodes(
        TaintFlowGraph $graph,
        string $cased_method_id,
        int $param_offset,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location,
    ): array {
        $argument_source_nodes = [];
        foreach ($storage->callable_param_argument_sources[$param_offset] ?? [] as $source_offset => $path_type) {
            $source_node = DataFlowNode::getForMethodArgument(
                $cased_method_id,
                $source_offset,
                $storage,
                $specialization_location,
            );
            $graph->addNode($source_node);
            $argument_source_nodes[] = [$source_node, $path_type];
        }

        // what the callables given to a parameter return: `@psalm-flow ($callback()) -> $callback()`
        $callable_sources = $storage->callable_param_argument_callable_sources[$param_offset] ?? [];
        foreach ($callable_sources as $source_offset => $path_type) {
            $source_node = DataFlowNode::getForCallableParamReturn(
                $cased_method_id,
                $source_offset,
                $storage,
                $specialization_location,
            );
            $graph->addNode($source_node);
            $argument_source_nodes[] = [$source_node, $path_type];
        }

        // what a store holds: `@psalm-flow Store::$data[*] -> $callback()` (see TaintStore::taintCall())
        foreach ($storage->taint_store_reads as $read) {
            if ($read['callable_param'] === $param_offset) {
                $read_node = DataFlowNode::getForCallableParamStoreRead(
                    $cased_method_id,
                    $param_offset,
                    $specialization_location,
                );
                $graph->addNode($read_node);
                $argument_source_nodes[] = [$read_node, 'arg'];

                break;
            }
        }

        // the object the method is called on: `@psalm-flow ($this) -> $callback()`
        if (isset($storage->callable_param_argument_this_sources[$param_offset])) {
            $receiver_node = DataFlowNode::getForCallReceiver($cased_method_id, $specialization_location);
            $graph->addNode($receiver_node);
            $argument_source_nodes[] = [$receiver_node, $storage->callable_param_argument_this_sources[$param_offset]];
        }

        return $argument_source_nodes;
    }

    /**
     * The ids of the callables $atomic is, or holds as an array of them, given to a parameter of type $param_type:
     * callable strings and arrays and invokable objects (closures and typed callables have theirs)
     *
     * @param array<string, true> $seen the recursive types already read, by their id
     * @return list<non-empty-lowercase-string>
     */
    private static function getCallableIds(
        Codebase $codebase,
        Atomic $atomic,
        ?Union $param_type,
        array &$seen = [],
    ): array {
        if ($atomic instanceof TArray || $atomic instanceof TKeyedArray) {
            $callable_method_id = $atomic instanceof TKeyedArray
                ? CallableTypeComparator::getCallableMethodIdFromTKeyedArray($atomic, $codebase)
                : null;

            if ($callable_method_id instanceof MethodIdentifier && self::takesCallables($param_type)) {
                return [strtolower((string) $callable_method_id)];
            }

            $param_value_type = $param_type === null || $param_type->hasMixed()
                ? null
                : self::getValueType($param_type) ?? Type::getNever();
            if (!self::takesCallables($param_value_type)) {
                return [];
            }

            $value_type = $atomic instanceof TArray ? $atomic->type_params[1] : $atomic->getGenericValueType();

            if ($value_type->getRecursiveParts() !== null) {
                $id = $value_type->getId() . ' ' . ($param_value_type?->getId() ?? '');

                if (isset($seen[$id])) {
                    return [];
                }

                $seen[$id] = true;
            }

            $callable_ids = [];
            foreach ($value_type->getAtomicTypes() as $value_atomic) {
                if ($value_atomic instanceof TClosure || $value_atomic instanceof TCallable) {
                    if ($value_atomic->callable_id !== null) {
                        $callable_ids[] = $value_atomic->callable_id;
                    }
                } else {
                    $callable_ids = [
                        ...$callable_ids,
                        ...self::getCallableIds($codebase, $value_atomic, $param_value_type, $seen),
                    ];
                }
            }

            return $callable_ids;
        }

        if (!self::takesCallables($param_type)) {
            return [];
        }

        if ($atomic instanceof TLiteralString) {
            $callable_id = CallableStringResolver::getId($codebase, $atomic->value);

            return $callable_id === null ? [] : [strtolower((string) $callable_id)];
        }

        if ($atomic instanceof TNamedObject
            && $codebase->classlike_storage_provider->has($atomic->value)
            && $codebase->methods->getDeclaringMethodId(new MethodIdentifier($atomic->value, '__invoke')) !== null
        ) {
            return [strtolower($atomic->value . '::__invoke')];
        }

        return [];
    }

    /**
     * Whether a parameter of type $param_type takes callables, which strings, arrays and objects may then be
     *
     * @psalm-pure
     */
    private static function takesCallables(?Union $param_type): bool
    {
        if ($param_type === null || $param_type->hasMixed() || $param_type->hasCallableType()) {
            return true;
        }

        foreach ($param_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TCallableString
                || $atomic instanceof TCallableObject
                || ($atomic instanceof TKeyedArray && $atomic->is_callable)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The type of the values of the arrays a parameter of type $param_type takes, if it takes arrays
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getValueType(Union $param_type): ?Union
    {
        $value_type = null;

        foreach ($param_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TArray) {
                $value_type = Type::combineUnionTypes($value_type, $atomic->type_params[1]);
            } elseif ($atomic instanceof TKeyedArray && !$atomic->is_callable) {
                $value_type = Type::combineUnionTypes($value_type, $atomic->getGenericValueType());
            }
        }

        return $value_type;
    }

    /**
     * Argument entry / sinks: connect each argument to the function's per-parameter node
     * (getForMethodArgument). This carries taint into an analyzed body (whose param->return
     * path completes the implicit return flow) and into any @psalm-taint-sink params,
     * which are registered as sinks here.
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function taintCallableParams(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        string $callable_id,
        FunctionLikeStorage $storage,
        array $args,
        ?CodeLocation $specialization_location,
    ): void {
        foreach ($storage->params as $i => $param) {
            if ($param->location === null) {
                continue;
            }

            foreach (self::callableArgIndices($storage->params, $args, $i) as $arg_index) {
                $arg_type = $statements_analyzer->node_data->getType($args[$arg_index]->value);

                if ($arg_type === null || !$arg_type->parent_nodes) {
                    continue;
                }

                $param_node = DataFlowNode::getForMethodArgument(
                    $callable_id,
                    $i,
                    $storage,
                    $specialization_location,
                );
                $graph->addNode($param_node);

                self::addParamSinks($graph, $param, $param_node);

                $takes_objects_and_others = ArgumentAnalyzer::mayTakeObjectsAndOthers($param);

                foreach ($arg_type->parent_nodes as $parent_node) {
                    $graph->addPath($parent_node, $param_node, 'arg');

                    if ($takes_objects_and_others) {
                        $graph->addArgument($parent_node, $param_node, ArgumentAnalyzer::mayBeObject($arg_type));
                    }
                }
            }
        }

        FuncGetArgsTaints::taintArguments(
            $statements_analyzer,
            $callable_id,
            $storage,
            $args,
            $specialization_location,
        );

        // the callables passed, which the body may call (see taintCallableParamCall())
        foreach ($storage->params as $i => $_) {
            foreach (self::callableArgIndices($storage->params, $args, $i) as $arg_index) {
                $arg_type = $statements_analyzer->node_data->getType($args[$arg_index]->value);

                if ($arg_type !== null) {
                    self::taintCallablePassedToParam(
                        $statements_analyzer,
                        $graph,
                        $callable_id,
                        $i,
                        $storage,
                        $specialization_location,
                        $arg_type,
                        new CodeLocation($statements_analyzer, $args[$arg_index]->value),
                    );
                }
            }
        }
    }

    public static function addParamSinks(
        TaintFlowGraph $graph,
        FunctionLikeParameter $param,
        DataFlowNode $param_node,
    ): void {
        if ($param->sinks) {
            $graph->addSink($param_node);
        }

        if ($param->value_sinks) {
            $graph->addArgumentValuesSink($param_node, $param->value_sinks);
        }

        $graph->addArgumentKeySinks($param_node, $param->key_sinks);
    }

    /**
     * The by-reference parameters of a callable invoked: what its body leaves in them flows into the
     * variables passed (see FunctionLikeAnalyzer::taintByRefParamsOut()). The value passed may still be
     * there, as another of the callables the call target may be can run.
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function taintCallableByRefParams(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        Context $context,
        string $callable_id,
        FunctionLikeStorage $storage,
        array $args,
        ?CodeLocation $specialization_location,
    ): void {
        foreach ($storage->params as $i => $param) {
            if (!$param->by_ref) {
                continue;
            }

            foreach (self::callableArgIndices($storage->params, $args, $i) as $arg_index) {
                $var_id = ExpressionIdentifier::getExtendedVarId(
                    $args[$arg_index]->value,
                    null,
                    $statements_analyzer,
                );

                if ($var_id === null || !isset($context->vars_in_scope[$var_id])) {
                    continue;
                }

                $out_node = DataFlowNode::getForMethodArgumentOut(
                    $callable_id,
                    $i,
                    $storage,
                    $specialization_location,
                );
                $graph->addNode($out_node);

                $context->vars_in_scope[$var_id] = $context->vars_in_scope[$var_id]->addParentNodes(
                    [$out_node->id => $out_node],
                );
            }
        }
    }

    /**
     * The storage of a closure from its id (see ClosureAnalyzer::getClosureId()), which starts with the
     * path of the file it is in.
     */
    public static function getClosureStorage(
        StatementsAnalyzer $statements_analyzer,
        string $closure_id,
    ): ?FunctionStorage {
        if (!str_ends_with($closure_id, ':-:closure')) {
            return null;
        }

        $file_path = substr($closure_id, 0, -strlen(':-:closure'));
        $file_path = substr($file_path, 0, (int) strrpos($file_path, ':'));
        $file_path = substr($file_path, 0, (int) strrpos($file_path, ':'));

        try {
            return $statements_analyzer->codebase->getClosureStorage($file_path, $closure_id);
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    private static function analyzeProxyCalls(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        FunctionLikeStorage $function_storage,
        ?DataFlowNode $return_node,
        Context $context,
    ): void {
        if ($function_storage->proxy_calls === null || $function_storage->proxy_calls === []) {
            return;
        }

        $fake_call_factory = new BuilderFactory();
        $attributes = $stmt->getAttributes();

        foreach ($function_storage->proxy_calls as $proxy_call) {
            $fake_call_arguments = self::proxyCallArguments(
                $statements_analyzer,
                $function_storage->params,
                $stmt->getArgs(),
                $proxy_call['params'],
                self::proxyTargetRequiredArgumentCount($statements_analyzer, $proxy_call['fqn']),
                $proxy_call['return'],
                $attributes,
            );

            if ($fake_call_arguments === null) {
                continue;
            }

            if (str_contains($proxy_call['fqn'], '::')) {
                [$fqcn, $method] = explode('::', $proxy_call['fqn']);
                $fake_call = $fake_call_factory->staticCall($fqcn, $method, $fake_call_arguments);
                $fake_call->setAttributes($attributes);
                $fake_call = self::bindProxyReceiver($statements_analyzer, $fake_call);
            } else {
                $fake_call = $fake_call_factory->funcCall($proxy_call['fqn'], $fake_call_arguments);
                $fake_call->setAttributes($attributes);
            }

            // the arguments were counted already
            $analyzer = $statements_analyzer->codebase->analyzer;
            $file_path = $statements_analyzer->getFilePath();
            $original_mixed_counts = $analyzer->getMixedCountsForFile($file_path);

            $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $fake_call, $context);

            $analyzer->setMixedCountsForFile($file_path, $original_mixed_counts);

            if ($analyzed === false) {
                continue;
            }

            $graph = $statements_analyzer->data_flow_graph;
            if ($graph === null || $return_node === null || !$proxy_call['return']) {
                continue;
            }

            $fake_call_type = $statements_analyzer->node_data->getType($fake_call);
            if ($fake_call_type !== null) {
                foreach ($fake_call_type->parent_nodes as $fake_call_node) {
                    $graph->addPath($fake_call_node, $return_node, 'return');
                }
            }
        }
    }

    /**
     * Forwards arguments in the annotation's order. Omitted parameters take their defaults when a supplied argument
     * follows them or the target requires them. Null if the call has no flow: a required parameter is omitted (the
     * original call reports it), or an input-only proxy gets none of its parameters.
     *
     * @param array<int, FunctionLikeParameter> $params
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int> $proxied_offsets
     * @param array<string, mixed> $attributes
     * @return list<PhpParser\Node\Arg>|null
     */
    private static function proxyCallArguments(
        StatementsAnalyzer $statements_analyzer,
        array $params,
        array $args,
        array $proxied_offsets,
        int $target_required_count,
        bool $returns,
        array $attributes,
    ): ?array {
        $fake_call_arguments = [];
        $omitted_parameters = [];
        $supplied = false;

        foreach ($proxied_offsets as $offset) {
            $arg_index = null;
            foreach (self::callableArgIndices($params, $args, $offset) as $candidate) {
                // an argument given explicitly wins over an unpacked one that might hold it
                if (!$args[$candidate]->unpack) {
                    $arg_index = $candidate;
                    break;
                }

                $arg_index ??= $candidate;
            }

            if ($arg_index === null) {
                $param = $params[$offset];
                if ($param->is_variadic) {
                    continue;
                }
                if (!$param->is_optional) {
                    return null;
                }

                $omitted_parameters[] = $param;
                continue;
            }

            foreach ($omitted_parameters as $param) {
                $fake_call_arguments[] = self::proxyDefaultArgument($statements_analyzer, $param, $attributes);
            }
            $omitted_parameters = [];
            $supplied = true;
            $fake_call_argument = clone $args[$arg_index];
            $fake_call_argument->name = null;
            $fake_call_arguments[] = $fake_call_argument;
        }

        if (!$supplied && !$returns && $proxied_offsets !== []) {
            return null;
        }

        foreach ($omitted_parameters as $param) {
            if (count($fake_call_arguments) >= $target_required_count) {
                break;
            }
            $fake_call_arguments[] = self::proxyDefaultArgument($statements_analyzer, $param, $attributes);
        }

        return $fake_call_arguments;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private static function proxyDefaultArgument(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeParameter $param,
        array $attributes,
    ): VirtualArg {
        $type = $param->resolveDefaultType($statements_analyzer->codebase->classlikes, $statements_analyzer);

        return new VirtualArg(
            new VirtualPipeValue($type ?? $param->type ?? Type::getMixed(), $attributes),
            attributes: $attributes,
        );
    }

    /**
     * The number of arguments a call to the target of a `@psalm-flow proxy` annotation needs, 0 if it is unknown.
     *
     * @param non-empty-string $fqn
     */
    private static function proxyTargetRequiredArgumentCount(StatementsAnalyzer $statements_analyzer, string $fqn): int
    {
        $codebase = $statements_analyzer->codebase;

        try {
            $separator = strpos($fqn, '::');
            if ($separator !== false) {
                $method = substr($fqn, $separator + 2);
                $class = self::getProxiedClass(
                    $statements_analyzer,
                    new PhpParser\Node\Name(substr($fqn, 0, $separator)),
                );
                $method_id = $class === null
                    ? null
                    : $codebase->methods->getDeclaringMethodId(new MethodIdentifier($class, strtolower($method)));
                if ($method_id === null) {
                    return 0;
                }
                $storage = $codebase->methods->getStorage($method_id);
            } else {
                $function_id = strtolower(
                    $codebase->functions->getFullyQualifiedFunctionNameFromString($fqn, $statements_analyzer),
                );
                if (!$codebase->functions->functionExists($statements_analyzer, $function_id)) {
                    return 0;
                }
                $storage = $codebase->functions->getStorage($statements_analyzer, $function_id);
            }
        } catch (UnexpectedValueException) {
            return 0;
        }

        return $storage->required_param_count ?? 0;
    }

    /**
     * The class a `@psalm-flow proxy` annotation names, null if it is unknown
     *
     * @psalm-capabilities read-props
     */
    private static function getProxiedClass(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Name $class_name,
    ): ?string {
        $codebase = $statements_analyzer->codebase;
        $class = $codebase->classlikes->getUnAliasedName(
            ClassLikeAnalyzer::getFQCLNFromNameObject($class_name, $statements_analyzer->getAliases()),
        );

        return $codebase->classlike_storage_provider->has($class) ? $class : null;
    }

    /**
     * The indices of the arguments among $args given to the parameter at offset $i of $params: the one at its
     * position or named after it, and if it is variadic those after it and those named after no other parameter. An
     * unpacked argument may hold the arguments of every parameter from its position on that no argument is named after,
     * and of a variadic one before it.
     *
     * @param array<int, FunctionLikeParameter> $params
     * @param array<int, PhpParser\Node\Arg> $args
     * @return list<int>
     * @psalm-mutation-free
     */
    public static function callableArgIndices(array $params, array $args, int $i): array
    {
        $param = $params[$i] ?? null;
        $indices = [];

        foreach ($args as $arg_index => $arg) {
            if ($arg->unpack) {
                $given = $arg_index <= $i || ($param !== null && $param->is_variadic);
            } elseif ($param === null) {
                $given = $arg->name === null && $arg_index === $i;
            } else {
                $given = ArgumentsAnalyzer::getParamOffsetOfArg($params, $arg, $arg_index) === $i;

                if ($given && $arg->name !== null && !$param->is_variadic) {
                    return [$arg_index];
                }
            }

            if ($given) {
                $indices[] = $arg_index;
            }
        }

        return $indices;
    }

    /**
     * An annotation naming an instance method models a call on an object of the named class.
     */
    private static function bindProxyReceiver(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $call,
    ): PhpParser\Node\Expr\StaticCall|VirtualMethodCall {
        if (!$call->class instanceof PhpParser\Node\Name || !$call->name instanceof PhpParser\Node\Identifier) {
            return $call;
        }

        $codebase = $statements_analyzer->codebase;
        $class = self::getProxiedClass($statements_analyzer, $call->class);
        if ($class === null) {
            return $call;
        }

        $method = $codebase->methods->getDeclaringMethodId(new MethodIdentifier($class, $call->name->toLowerString()));
        if ($method === null || $codebase->methods->getStorage($method)->is_static) {
            return $call;
        }

        $attributes = $call->getAttributes();
        return new VirtualMethodCall(
            new VirtualPipeValue(new Union([new TNamedObject($class, definite_class: true)]), $attributes),
            $call->name,
            $call->getArgs(),
            $attributes,
        );
    }

    /**
     * Resolves the storage for a called function id, or null if it has none
     *
     * @param non-empty-lowercase-string $function_id
     */
    private static function getCallableStorage(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
    ): ?FunctionStorage {
        $codebase = $statements_analyzer->codebase;

        // the closure of a method has the method's id
        if (str_contains($function_id, '::')) {
            return null;
        }

        if ($codebase->functions->functionExists($statements_analyzer, $function_id)) {
            return $codebase->functions->findStorage($statements_analyzer, $function_id);
        }

        // a builtin of an extension the PHP running Psalm lacks: what the call map says of it
        return InternalCallMapHandler::inCallMap($function_id)
            ? $codebase->functions->getStorageForSymbolLookup($function_id, $statements_analyzer->getFilePath())
            : null;
    }

    /**
     * The nodes of what the callables $callable_type holds leave in their by-reference parameters when they return
     * (see FunctionLikeAnalyzer::taintByRefParamsOut()), by their ids
     *
     * @return array<string, DataFlowNode>
     */
    public static function getCallableByRefOutNodes(
        StatementsAnalyzer $statements_analyzer,
        Union $callable_type,
    ): array {
        $nodes = [];
        foreach ($callable_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TClosure || $atomic instanceof TCallable) {
                $callable_ids = $atomic->callable_id === null ? [] : [$atomic->callable_id];
            } else {
                $callable_ids = self::getCallableIds($statements_analyzer->codebase, $atomic, null);
            }

            foreach ($callable_ids as $callable_id) {
                [$storage, $target_id] = self::getCallableTarget($statements_analyzer, $callable_id)
                    ?? [self::getClosureStorage($statements_analyzer, $callable_id), $callable_id];
                if ($storage === null) {
                    continue;
                }

                foreach ($storage->params as $i => $param) {
                    if ($param->by_ref) {
                        $node = DataFlowNode::getForMethodArgumentOut($target_id, $i, $storage);
                        $nodes[$node->id] = $node;
                    }
                }
            }
        }

        return $nodes;
    }

    /**
     * Adds the sources a call of the function-like $callable_id names returns into $return_node
     */
    private static function taintUsingCallableStorage(
        Codebase $codebase,
        string $callable_id,
        FunctionLikeStorage $storage,
        TaintFlowGraph $graph,
        DataFlowNode $return_node,
    ): void {
        if ($storage instanceof MethodStorage) {
            MethodCallReturnTypeFetcher::taintUsingStorage(
                $codebase,
                MethodIdentifier::wrap($callable_id),
                $storage,
                $graph,
                $return_node,
            );
        } else {
            self::taintUsingStorage($storage, $graph, $return_node, $codebase->getInputTaints());
        }
    }

    /**
     * The function-like a callable id names, and the id the nodes of its body have: those of a method are keyed by
     * the class its body is analyzed as one of
     *
     * @param non-empty-lowercase-string $callable_id
     * @return array{FunctionLikeStorage, string}|null
     */
    private static function getCallableTarget(StatementsAnalyzer $statements_analyzer, string $callable_id): ?array
    {
        if (!str_contains($callable_id, '::')) {
            $storage = self::getCallableStorage($statements_analyzer, $callable_id);

            return $storage === null ? null : [$storage, $callable_id];
        }

        $codebase = $statements_analyzer->codebase;
        $method_id = MethodIdentifier::wrap($callable_id);

        if (!$codebase->classlike_storage_provider->has($method_id->fq_class_name)) {
            return null;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null || !$codebase->methods->hasStorage($declaring_method_id)) {
            return null;
        }

        return [
            $codebase->methods->getStorage($declaring_method_id),
            FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $method_id),
        ];
    }


    // function id => offset of the argument holding the stream path.
    // Only functions that *return* the stream contents belong here (readfile()
    // writes to the output buffer and returns a byte count, so it is excluded).
    /** @var array<string, int> */
    private const SOURCE_PATH_ARG = [
        'fopen' => 0,
        'file_get_contents' => 0,
        'file' => 0,
        'splfileobject::__construct' => 0,
    ];

    /**
     * The builtins calling a callable with what they read from the terminal => the offset of the parameter taking it
     *
     * @var array<string, int>
     */
    private const TERMINAL_CALLBACK_ARG = [
        'readline_callback_handler_install' => 1,
    ];

    /**
     * fopen(), file_get_contents(), file() or the constructor of SplFileObject called with a literal 'php://input' or
     * 'php://stdin' path, or with a URL the analysis can tell has a network scheme
     * (`https://`, `ftp://`...), read user-controlled data, so their return value
     * becomes a taint source: whoever runs the server chooses what it answers.
     *
     * This is not expressible as a stub because the source is conditional on the
     * literal argument *value*; stream reading functions that merely relay their
     * handle's taint (fgets, fread, stream_get_contents, ...) are instead annotated
     * with @psalm-flow in the stubs.
     *
     * These are callmap-only functions, so they never get a FunctionLikeStorage and
     * are skipped by {@see self::taintReturnType()}.
     */
    public static function taintPhpInputSource(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall|PhpParser\Node\Expr\New_ $stmt,
        string $function_id,
        Union &$stmt_type,
        Context $context,
    ): void {
        if (!$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            return;
        }

        $function_id = strtolower($function_id);

        if (!isset(self::SOURCE_PATH_ARG[$function_id])) {
            return;
        }

        $offset = self::SOURCE_PATH_ARG[$function_id];
        $args = $stmt->getArgs();

        if (!isset($args[$offset])) {
            return;
        }

        $path_arg = $args[$offset]->value;
        $arg_type = $statements_analyzer->node_data->getType($path_arg);

        if ($arg_type && $arg_type->isSingleStringLiteral()) {
            $path = strtolower($arg_type->getSingleStringLiteral()->value);
        }

        if (!isset($path) || ($path !== 'php://input' && $path !== 'php://stdin')) {
            $prefixes = ConcatAnalyzer::getLiteralPrefixes($statements_analyzer, $path_arg);

            if ($prefixes === [] || !array_all(
                $prefixes,
                static fn(string $prefix): bool => preg_match('~^(https?|ftps?)://~i', $prefix) === 1,
            )) {
                return;
            }

            $path = 'url';
        }

        $stmt_type = InternalTaintSourceMap::addSource(
            $graph,
            $statements_analyzer,
            $stmt,
            $function_id . '(' . $path . ')',
            $statements_analyzer->codebase->getInputTaints(),
            $context,
            $stmt_type,
        );
    }

    private static function taintTerminalCallback(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        Context $context,
    ): void {
        $function_id = strtolower($function_id);
        $offset = self::TERMINAL_CALLBACK_ARG[$function_id] ?? null;
        $graph = $offset === null ? null : $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($offset === null || $graph === null) {
            return;
        }

        $location = null;

        foreach ($stmt->getArgs() as $i => $arg) {
            $type = ($arg->name === null ? $i === $offset : $arg->name->name === 'callback')
                ? $statements_analyzer->node_data->getType($arg->value)
                : null;

            if ($type === null) {
                continue;
            }

            $location ??= new CodeLocation($statements_analyzer, $stmt);
            $source = InternalTaintSourceMap::addSource(
                $graph,
                $statements_analyzer,
                $stmt,
                $function_id,
                $statements_analyzer->codebase->getInputTaints(),
                $context,
                Type::getString(),
            );
            $value_node = DataFlowNode::getForAssignment($function_id . ' line', $location);
            $graph->addNode($value_node);

            foreach ($source->parent_nodes as $source_node) {
                $graph->addPath($source_node, $value_node, '=');
            }

            self::taintCallablesGiven($statements_analyzer, $graph, $function_id, $type, $value_node, $location);
        }
    }

    /**
     * The builtins that read from outside the program (sockets, network streams, http clients)
     * return user-controlled data: see dictionaries/InternalTaintSourceMap.php and FilterInputTaints. What those
     * computing hashes return must be compared with hash_equals(): see HashTaints.
     */
    private static function taintInternalSource(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        Union &$stmt_type,
        Context $context,
    ): void {
        $stmt_type = HashTaints::taintCall($statements_analyzer, $stmt, $function_id, $stmt_type);

        $stmt_type = FilterInputTaints::taintCall($statements_analyzer, $stmt, $function_id, $stmt_type, $context);
        $stmt_type = FuncGetArgsTaints::taintResult(
            $statements_analyzer,
            $stmt,
            $function_id,
            $context,
            $stmt_type,
        );

        $stmt_type = MemoryStreamTaints::taintCall($statements_analyzer, $stmt, $function_id, $context, $stmt_type);
        $stmt_type = RekeyedArrayTaints::taintCall($statements_analyzer, $stmt, $function_id, $context, $stmt_type);

        self::taintTerminalCallback($statements_analyzer, $stmt, $function_id, $context);

        $taints = InternalTaintSourceMap::getTaints(
            $function_id,
            'return',
            $statements_analyzer->codebase->getInputTaints(),
        );

        if ($taints === 0 || !$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            return;
        }

        $stmt_type = InternalTaintSourceMap::addSource(
            $graph,
            $statements_analyzer,
            $stmt,
            $function_id,
            $taints,
            $context,
            $stmt_type,
        );
    }

    /**
     * The builtins only declared by the call map have no storage for `@psalm-flow`: the taints of the arguments
     * given to the parameters dictionaries/InternalTaintFlowMap.php lists flow into what this call returns, and the
     * callables given to them are called and return as dictionaries/InternalTaintCallableFlowMap.php says.
     */
    private static function taintInternalFlows(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        TCallable $callmap_callable,
        Union &$stmt_type,
        Context $context,
    ): void {
        if (!$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            return;
        }

        if ($function_id === 'array_column'
            && self::taintArrayColumn($statements_analyzer, $graph, $stmt, $stmt_type)
        ) {
            return;
        }

        if ($function_id === 'filter_var_array'
            && FilterInputTaints::filtersVarArray($statements_analyzer, $stmt->getArgs())
        ) {
            return;
        }

        $params = $callmap_callable->params ?? [];
        $flows = InternalCallMapHandler::getReturnTaintFlows($function_id, $params);
        $callable_return_nodes = self::taintInternalCallables(
            $statements_analyzer,
            $graph,
            $stmt,
            $function_id,
            $params,
        );

        if ($flows === [] && $callable_return_nodes === []) {
            return;
        }

        // the return value of a builtin whose calls return what was given to the others is the same for every call
        $return_node = DataFlowNode::getForCallableReturn(
            $function_id,
            InternalCallMapHandler::keepsStateBetweenCalls($function_id)
                ? null
                : new CodeLocation($statements_analyzer, $stmt),
        );
        $graph->addNode($return_node);

        $input_taints = $statements_analyzer->codebase->getInputTaints();
        $removed_taints = InternalCallMapHandler::getReturnRemovedTaints($function_id)
            | $stmt_type->getTaintsToRemove($input_taints);

        $args = $stmt->getArgs();
        $call_path_type = DecodingCalls::getPathType($statements_analyzer, $function_id, $args, $params);
        foreach ($flows as $offset => $path_type) {
            foreach (self::callableArgIndices($params, $args, $offset) as $arg_offset) {
                $arg_type = $statements_analyzer->node_data->getType($args[$arg_offset]->value);
                if ($arg_type === null) {
                    continue;
                }

                if ($args[$arg_offset]->unpack) {
                    $arg_type = ArgumentAnalyzer::getUnpackedArgumentElement(
                        $statements_analyzer,
                        $args[$arg_offset]->value,
                        $arg_type,
                        $params[$offset],
                        max(0, $offset - $arg_offset),
                        $context,
                    );
                    if ($arg_type === null) {
                        continue;
                    }
                }

                $arg_path_type = $call_path_type ?? $path_type;
                if (str_ends_with($arg_path_type, TaintFlowGraph::ARRAY_CONVERSION_SUFFIX)
                    && CastAnalyzer::getArrayConversionSuffix($arg_type) === ''
                ) {
                    $arg_path_type = substr($arg_path_type, 0, -strlen(TaintFlowGraph::ARRAY_CONVERSION_SUFFIX));
                }

                foreach ($arg_type->parent_nodes as $parent_node) {
                    $graph->addPath(
                        $parent_node,
                        $return_node,
                        $arg_path_type,
                        0,
                        $removed_taints | $arg_type->getTaintsToRemove($input_taints),
                        0,
                        self::getRestoredTaints($function_id, $args),
                    );
                }
            }
        }

        foreach ($callable_return_nodes as [$callable_return_node, $path_type]) {
            $graph->addPath($callable_return_node, $return_node, $path_type, 0, $removed_taints);
        }

        // the properties of the object, under their names
        $properties_node = $function_id === 'get_object_vars' && isset($args[0]) && !$args[0]->unpack
            ? ReceiverPropertyTaints::readAsArray(
                $statements_analyzer,
                $statements_analyzer->node_data->getType($args[0]->value) ?? Type::getMixed(),
                new CodeLocation($statements_analyzer, $stmt),
                true,
            )
            : null;

        if ($properties_node !== null) {
            $graph->addPath($properties_node, $return_node, '=');
        }

        $stmt_type = $stmt_type->addParentNodes([$return_node->id => $return_node]);
    }

    /**
     * Calls the callables given to the parameters of the builtin $function_id, only declared by the call map, with
     * what is given to the others, as dictionaries/InternalTaintCallableFlowMap.php says: the arguments of a builtin
     * without storage have no nodes of its parameters, so the callables are given what the arguments hold.
     *
     * @param list<FunctionLikeParameter> $params
     * @return list<array{DataFlowNode, string}> the nodes of what the callables return that the call returns, and the
     *                                           types of their paths
     */
    private static function taintInternalCallables(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        array $params,
    ): array {
        $storage = new FunctionStorage();
        $storage->setParams($params);
        InternalCallMapHandler::addCallableTaintFlows($storage, $function_id);

        $callable_offsets = $storage->callable_param_argument_sources
            + $storage->callable_param_argument_callable_sources
            + $storage->return_source_callable_params;
        if ($callable_offsets === []) {
            return [];
        }

        $call_location = new CodeLocation($statements_analyzer, $stmt);
        $args = $stmt->getArgs();
        $node_data = $statements_analyzer->node_data;

        foreach ($callable_offsets as $callable_offset => $_) {
            $argument_source_nodes = [];
            $sources = $storage->callable_param_argument_sources[$callable_offset] ?? [];
            foreach ($sources as $source_offset => $path_type) {
                foreach (self::callableArgIndices($params, $args, $source_offset) as $arg_offset) {
                    foreach ($node_data->getType($args[$arg_offset]->value)->parent_nodes ?? [] as $parent_node) {
                        $argument_source_nodes[] = [$parent_node, $path_type];
                    }
                }
            }

            $callable_sources = $storage->callable_param_argument_callable_sources[$callable_offset] ?? [];
            foreach ($callable_sources as $source_offset => $path_type) {
                $source_node = DataFlowNode::getForCallableParamReturn(
                    $function_id,
                    $source_offset,
                    $storage,
                    $call_location,
                );
                $graph->addNode($source_node);
                $argument_source_nodes[] = [$source_node, $path_type];
            }

            foreach (self::callableArgIndices($params, $args, $callable_offset) as $arg_offset) {
                $callable_type = $node_data->getType($args[$arg_offset]->value);
                if ($callable_type === null) {
                    continue;
                }

                self::taintCallablePassedToParam(
                    $statements_analyzer,
                    $graph,
                    $function_id,
                    $callable_offset,
                    $storage,
                    $call_location,
                    $callable_type,
                    new CodeLocation($statements_analyzer, $args[$arg_offset]->value),
                    $argument_source_nodes,
                );
            }
        }

        $return_nodes = [];
        foreach ($storage->return_source_callable_params as $offset => $path_type) {
            $return_node = DataFlowNode::getForCallableParamReturn($function_id, $offset, $storage, $call_location);
            $graph->addNode($return_node);
            $return_nodes[] = [$return_node, $path_type];
        }

        return $return_nodes;
    }

    /**
     * What array_column() returns holds, as its values, what each row of the array holds under the column key (the
     * whole rows if it is null) and, as its keys, what they hold under the index key: a literal key fetches only that
     * key of each row, as `$row['key']` does. A row that may not be an array (an object, whose public properties
     * array_column() also reads) gives everything it holds.
     *
     * @return bool false if the arguments can't be told apart (an unpacked argument)
     */
    private static function taintArrayColumn(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        PhpParser\Node\Expr\FuncCall $stmt,
        Union &$stmt_type,
    ): bool {
        $param_names = ['array', 'column_key', 'index_key'];
        $args = [];

        foreach ($stmt->getArgs() as $offset => $arg) {
            if ($arg->unpack) {
                return false;
            }

            if ($arg->name !== null) {
                $name = $arg->name->name;
            } elseif (isset($param_names[$offset])) {
                $name = $param_names[$offset];
            } else {
                return false;
            }

            $args[$name] = $statements_analyzer->node_data->getType($arg->value);
        }

        $array_type = $args['array'] ?? null;

        if ($array_type === null || !$array_type->parent_nodes) {
            return true;
        }

        $location = new CodeLocation($statements_analyzer, $stmt);

        $row_node = DataFlowNode::getForAssignment('array_column row', $location);
        $graph->addNode($row_node);

        foreach ($array_type->parent_nodes as $parent_node) {
            $graph->addPath(
                $parent_node,
                $row_node,
                'arrayvalue-fetch',
                0,
                $array_type->getTaintsToRemove($statements_analyzer->codebase->getInputTaints()),
            );
        }

        $return_node = DataFlowNode::getForCallableReturn('array_column', $location);
        $graph->addNode($return_node);

        $rows_are_arrays = self::holdsOnlyArrays($array_type);

        $key_paths = ['column_key' => 'arrayvalue-assignment', 'index_key' => 'arraykey-assignment'];

        foreach ($key_paths as $key => $path_type) {
            $key_type = $args[$key] ?? null;

            if ($key_type === null || $key_type->isNull()) {
                // the whole rows, or without an index key the keys of a list
                if ($key === 'column_key') {
                    $graph->addPath($row_node, $return_node, $path_type);
                }

                continue;
            }

            $literal_key = null;

            if ($key_type->isSingleStringLiteral()) {
                $literal_key = $key_type->getSingleStringLiteral()->value;
            } elseif ($key_type->isSingleIntLiteral()) {
                $literal_key = (string) $key_type->getSingleIntLiteral()->value;
            }

            $column_node = DataFlowNode::getForAssignment('array_column ' . $key, $location);
            $graph->addNode($column_node);
            $graph->addPath(
                $row_node,
                $column_node,
                'arrayvalue-fetch' . ($literal_key !== null ? '-\'' . $literal_key . '\'' : ''),
            );
            $graph->addPath($column_node, $return_node, $path_type);

            if (!$rows_are_arrays) {
                $object_column_node = DataFlowNode::getForAssignment('array_column object ' . $key, $location);
                $graph->addNode($object_column_node);
                $graph->addPath($row_node, $object_column_node, '=');
                $graph->addPath($object_column_node, $return_node, $path_type);
            }
        }

        $stmt_type = $stmt_type->addParentNodes([$return_node->id => $return_node]);

        return true;
    }

    /**
     * Whether the values of the arrays of $type are arrays only
     *
     * @psalm-mutation-free
     */
    private static function holdsOnlyArrays(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                $value_type = $atomic_type->getGenericValueType();
            } elseif ($atomic_type instanceof TArray) {
                $value_type = $atomic_type->type_params[1];
            } else {
                return false;
            }

            foreach ($value_type->getAtomicTypes() as $value_atomic_type) {
                if (!$value_atomic_type instanceof TArray && !$value_atomic_type instanceof TKeyedArray) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The taints a call removes because of the arguments it is given (`@psalm-taint-escape ($escape is true ? "html" :
     * null)`): a condition the arguments can't decide removes nothing
     *
     * @param array<PhpParser\Node\Arg> $args the arguments of a PHP call, if any: an unpacked one removes nothing
     */
    public static function getConditionallyRemovedTaints(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        TemplateResult $template_result,
        array $args = [],
    ): int {
        if ($storage->conditionally_removed_taints === []) {
            return 0;
        }

        // the parameters an unpacked argument gives are inferred from all of its items, of which it may lack those
        // after the first: `json_encode(...$args)` may be without the flags of the second item
        if (array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)) {
            return 0;
        }

        $conditionally_removed_taints = 0;

        foreach ($storage->conditionally_removed_taints as $conditionally_removed_taint) {
            $branches = [];
            $possible_branches = TypeExpander::expandUnion(
                $codebase,
                TemplateInferredTypeReplacer::replace(
                    self::numberBranches($conditionally_removed_taint, $branches),
                    $template_result,
                    $codebase,
                ),
                null,
                null,
                null,
                true,
                true,
            );

            // only what every branch the arguments leave possible removes is removed
            $removed_taints = ~0;
            foreach ($possible_branches->getAtomicTypes() as $branch_number) {
                $branch_taints = 0;
                $branch = $branch_number instanceof TLiteralInt ? $branches[$branch_number->value] ?? null : null;
                $literal_strings = $branch === null || $branch->isNullable() ? [] : $branch->getLiteralStrings();
                foreach ($literal_strings as $literal_string) {
                    $taint = $codebase->getOrRegisterEscapedTaint($literal_string->value, $storage->location);
                    if ($taint !== null) {
                        $branch_taints |= TaintFlowGraph::withSecretKeys($taint);
                    }
                }

                $removed_taints &= $branch_taints;
            }

            $conditionally_removed_taints |= $removed_taints;
        }

        return $conditionally_removed_taints;
    }

    /**
     * $type with the types its conditional types can give replaced by their offsets in $branches: several types of a
     * union are then as many possible branches, not the taints of one of them (`"html"|"has_quotes"`)
     *
     * @param list<Union> $branches
     * @param-out list<Union> $branches
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function numberBranches(Union $type, array &$branches): Union
    {
        $conditional = $type->isSingleAtomic() ? $type->getSingleAtomic() : null;

        if (!$conditional instanceof TConditional) {
            $branches[] = $type;

            return Type::getInt(false, count($branches) - 1);
        }

        return new Union([$conditional->setTypes(
            null,
            null,
            self::numberBranches($conditional->if_type, $branches),
            self::numberBranches($conditional->else_type, $branches),
        )]);
    }

    /**
     * A node of the call's own, when what it removes depends on its arguments or the handlers add or remove taints:
     * $function_call_node may be shared with the other calls, the last call deciding for all
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function addEscapedCallNode(
        TaintFlowGraph|CombinedFlowGraph|VariableUseGraph $graph,
        ?TaintFlowGraph $taint_flow_graph,
        string $function_id,
        CodeLocation $node_location,
        DataFlowNode $function_call_node,
        int $added_taints,
        int $removed_taints,
        int $call_added_taints,
    ): DataFlowNode {
        $assignment_node = DataFlowNode::getForAssignment($function_id . '-escaped', $node_location);

        $graph->addNode($assignment_node);

        $graph->addPath(
            $function_call_node,
            $assignment_node,
            'conditionally-escaped',
            $added_taints,
            $removed_taints,
        );

        // what a handler adds to the call is there whatever the call is given
        $source_taints = $call_added_taints & ~$removed_taints;
        if ($source_taints !== 0 && $taint_flow_graph) {
            $taint_flow_graph->addSource($assignment_node->setTaints($source_taints));
        }

        return $assignment_node;
    }

    /**
     * Gives the result of the call its parent node: the node of the call, or a node of its own for what this call alone
     * adds and removes (see addEscapedCallNode())
     *
     * @return array{int, int} the taints the paths into $function_call_node add and remove for this call: none when it
     *   isn't specialized, since every call takes those paths
     */
    private static function addCallResultNode(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph|CombinedFlowGraph|VariableUseGraph $graph,
        ?TaintFlowGraph $taint_flow_graph,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        string $cased_function_id,
        FunctionLikeStorage $function_storage,
        TemplateResult $template_result,
        Context $context,
        CodeLocation $node_location,
        ?CodeLocation $specialization_location,
        DataFlowNode $function_call_node,
        Union &$stmt_type,
    ): array {
        $codebase = $statements_analyzer->codebase;

        // the handlers know a function by the name called
        $named_call = $stmt->name instanceof PhpParser\Node\Name || $function_storage instanceof MethodStorage
            ? $stmt
            : new VirtualFuncCall(
                new VirtualFullyQualified($function_id, $stmt->name->getAttributes()),
                $stmt->getArgs(),
                $stmt->getAttributes(),
            );
        [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($named_call, $context);

        [$call_added_taints, $call_removed_taints] = $taint_flow_graph
            ? $codebase->config->eventDispatcher->dispatchAddRemoveCallTaints(
                new AddRemoveCallTaintsEvent($codebase, $cased_function_id, null, null, $node_location),
            )
            : [0, 0];

        $conditionally_removed_taints = self::getConditionallyRemovedTaints(
            $codebase,
            $function_storage,
            $template_result,
            $stmt->getArgs(),
        );

        $added_taints |= $call_added_taints;
        $removed_taints |= $call_removed_taints;

        $result_node = $conditionally_removed_taints
            || $call_added_taints !== 0
            || $call_removed_taints !== 0
            || ($specialization_location === null && ($added_taints !== 0 || $removed_taints !== 0))
            ? self::addEscapedCallNode(
                $graph,
                $taint_flow_graph,
                $function_id,
                $node_location,
                $function_call_node,
                $added_taints,
                $removed_taints | $conditionally_removed_taints,
                $call_added_taints,
            )
            : $function_call_node;

        $stmt_type = $stmt_type->addParentNodes([$result_node->id => $result_node]);

        return $specialization_location === null
            ? [0, 0]
            : [$added_taints, $removed_taints | $conditionally_removed_taints];
    }

    private static function taintReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        string $cased_function_id,
        FunctionLikeStorage $function_storage,
        Union &$stmt_type,
        TemplateResult $template_result,
        Context $context,
    ): ?DataFlowNode {
        if (!$graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
            return null;
        }
        $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        $codebase = $statements_analyzer->codebase;

        $node_location = new CodeLocation($statements_analyzer, $stmt);

        $specialization_location = TaintFlowGraph::isCallSpecialized(
            $taint_flow_graph,
            $codebase,
            $function_storage,
            $node_location,
        ) ? $node_location : null;

        $function_call_node = DataFlowNode::getForMethodReturn(
            $cased_function_id,
            $function_storage,
            $specialization_location,
        );
        $graph->addNode($function_call_node);

        [$added_taints, $removed_taints] = self::addCallResultNode(
            $statements_analyzer,
            $graph,
            $taint_flow_graph,
            $stmt,
            $function_id,
            $cased_function_id,
            $function_storage,
            $template_result,
            $context,
            $node_location,
            $specialization_location,
            $function_call_node,
            $stmt_type,
        );

        if (!$taint_flow_graph) {
            return $function_call_node;
        }

        $args = $stmt->getArgs();
        $removed_taints |= $function_storage->removed_taints;

        if ($function_storage->return_source_params) {
            if ($function_id === 'preg_replace' && count($args) > 2) {
                $removed_taints |= self::getTaintsRemovedByPregReplace($statements_analyzer, $args[0], $args[1]);
            }

            [
                $arg_removed_taints,
                $position_removed_taints,
                $arg_position_removed_taints,
                $arg_restored_taints,
            ] = $function_id === 'sprintf' || $function_id === 'vsprintf'
                ? self::taintFormattedValues(
                    $statements_analyzer,
                    $taint_flow_graph,
                    $function_storage,
                    $function_id,
                    $args,
                    $specialization_location,
                )
                : [[], 0, [], []];

            if (!self::taintUndoneEncoding(
                $statements_analyzer,
                $taint_flow_graph,
                $function_storage,
                $function_id,
                $args,
                $specialization_location,
                $function_call_node,
                $removed_taints,
                $added_taints,
            )) {
                [$removed_from_base64, $added_to_base64] = Base64Characters::getRemovedAndAddedTaints(
                    $statements_analyzer,
                    $function_id,
                    $args,
                );

                self::taintUsingFlows(
                    $function_storage,
                    $taint_flow_graph,
                    $function_id,
                    $args,
                    $specialization_location,
                    $function_call_node,
                    $codebase->getInputTaints(),
                    $removed_taints,
                    $added_taints | $added_to_base64,
                    $arg_removed_taints,
                    $position_removed_taints | $removed_from_base64,
                    $arg_position_removed_taints,
                    $arg_restored_taints,
                    $function_id === 'implode' || $function_id === 'join'
                        ? self::getImplodedListFlows($statements_analyzer, $args)
                        : [],
                    DecodingCalls::getPathType($statements_analyzer, $function_id, $args, $function_storage->params),
                );
            }
        }

        self::taintUsingCallableFlows(
            $codebase,
            $function_storage,
            $taint_flow_graph,
            $cased_function_id,
            null,
            $specialization_location,
            $function_call_node,
            $removed_taints,
            $added_taints,
        );

        self::taintUsingStorage($function_storage, $taint_flow_graph, $function_call_node, $codebase->getInputTaints());

        $stmt_type = self::taintDeclaredEffects(
            $statements_analyzer,
            $taint_flow_graph,
            $function_storage,
            $args,
            $cased_function_id,
            null,
            $node_location,
            $specialization_location,
            $stmt_type,
            $context,
        );

        return $function_call_node;
    }

    /**
     * What the declaration of a function-like says its call stores and reads (keyed stores, databases), and which of
     * its arguments are sinks, or what it returns a source, for the arguments it is given
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param string $cased_function_id the function called, or the callable invoked
     * @param ?MethodIdentifier $method_id the method called, if it is one
     */
    public static function taintDeclaredEffects(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        FunctionLikeStorage $storage,
        array $args,
        string $cased_function_id,
        ?MethodIdentifier $method_id,
        CodeLocation $call_location,
        ?CodeLocation $specialization_location,
        Union $stmt_type,
        ?Context $context = null,
    ): Union {
        // the stores (`static::$data`) and the statements of a method may depend on the object or the class it is
        // called on, which a callable doesn't tell
        if ($method_id === null) {
            $stmt_type = TaintStore::taintCall(
                $statements_analyzer,
                $graph,
                $storage,
                $args,
                $call_location,
                $stmt_type,
                $cased_function_id,
                null,
                $specialization_location,
            );

            $stmt_type = DatabaseTaints::taintCall(
                $statements_analyzer,
                $graph,
                DatabaseTaints::getSpecs($cased_function_id, $storage),
                $storage,
                $args,
                $call_location,
                $stmt_type,
                $context,
            );
        }

        ConditionalTaintSinks::taintCall(
            $statements_analyzer,
            $graph,
            $storage,
            $args,
            $cased_function_id,
            $call_location,
        );

        return ConditionalTaintSources::taintCall(
            $statements_analyzer,
            $graph,
            $storage,
            $args,
            $cased_function_id,
            $call_location,
            $stmt_type,
            $method_id,
        );
    }

    /**
     * The taints preg_replace() removes when it replaces every character but those of a class (`/[^a-z]/`)
     *
     * @psalm-capabilities read-props
     */
    private static function getTaintsRemovedByPregReplace(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $pattern_arg,
        PhpParser\Node\Arg $replacement_arg,
    ): int {
        $pattern_type = $statements_analyzer->node_data->getType($pattern_arg->value);
        $replacement_type = $statements_analyzer->node_data->getType($replacement_arg->value);

        if (!$pattern_type?->isSingleStringLiteral() || !$replacement_type?->isSingleStringLiteral()) {
            return 0;
        }

        $regex = $pattern_type->getSingleStringLiteral()->value;
        $replacement = $replacement_type->getSingleStringLiteral()->value;

        $delimiter = substr($regex, 0, 1);
        $pattern = trim(substr($regex, 1, -1));

        if (!str_starts_with($pattern, '[^') || !str_ends_with($pattern, ']')) {
            return 0;
        }

        $kept_characters = substr($pattern, 2, -1);

        // the result holds the replacement too, where `$0` or `\1` puts back what the class removes
        if (!self::simpleExclusion($kept_characters, $delimiter)
            || strspn($replacement, self::SIMPLE_REPLACEMENT_CHARACTERS) !== strlen($replacement)
        ) {
            return 0;
        }

        // letters, digits and spaces are SQL syntax outside quotes, as in `0 union select`
        return TaintKind::INPUT_HTML
            | TaintKind::INPUT_HAS_QUOTES
            | TaintKind::INPUT_SQL
            | (PatternCharacters::getTaintsRemoved(
                $delimiter . '^[' . $kept_characters . preg_quote($replacement, $delimiter) . ']*\\z'
                    . substr($regex, -1),
            ) & TaintKind::INPUT_SQL_UNQUOTED);
    }

    /**
     * What sprintf() or vsprintf() does to the values it formats: where they are in the string returned, and what they
     * are formatted as. Adds the sinks of the places they are in.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array{array<int, int>, int, array<int, int>, array<int, int>} $arg_removed_taints,
     *   $position_removed_taints, $arg_position_removed_taints and $arg_restored_taints of taintUsingFlows()
     */
    private static function taintFormattedValues(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        FunctionLikeStorage $function_storage,
        string $function_id,
        array $args,
        ?CodeLocation $specialization_location,
    ): array {
        $values_in_array = $function_id === 'vsprintf';
        $format_arg = self::getSprintfFormatArg($args);
        $format_type = $format_arg ? $statements_analyzer->node_data->getType($format_arg->value) : null;
        $formats = $format_type && $format_type->allStringLiterals()
            ? ConcatAnalyzer::getLiteralValues($format_type)
            : [];
        // the only formats there can be
        $known_formats = $format_type && !$format_type->isFromTypeVariable() ? $formats : [];

        $position_removed_taints = 0;
        $arg_restored_taints = [];

        // the values formatted after the start of a URL fixing its server can't choose it
        if ($format_arg) {
            $prefixes = [];
            $format_starts = ConcatAnalyzer::getLiteralPrefixes($statements_analyzer, $format_arg->value);

            foreach ($format_starts as $format_start) {
                // the text formatted before the first conversion specification
                preg_match('~^(?:[^%]|%%)*~', $format_start, $matches);
                $prefixes[] = str_replace('%%', '%', $matches[0] ?? '');
            }

            $position_removed_taints = ConcatAnalyzer::getTaintsRemovedAfterUrlOrigins($prefixes);

            $starting_arg = $values_in_array ? null : self::getArgSprintfFormatsStartWith($format_starts);

            // a precision cuts the end of the value formatted (see getRestoredTaints())
            $cut_taints = $known_formats !== [] && !self::hasSprintfPrecision($known_formats)
                ? 0
                : TaintKind::SHADOW_URL_PATH;

            foreach ($args as $i => $_) {
                $arg_restored_taints[$i] = TaintShadows::restoredBy($prefixes, $i === $starting_arg) | $cut_taints;
            }
        }

        $arg_removed_taints = $known_formats !== []
            ? self::getTaintsRemovedBySprintfFormats(
                $known_formats,
                $args,
                $statements_analyzer->codebase->getInputTaints(),
                $values_in_array,
            )
            : [];

        // where the values are embedded in the formatted string
        $arg_position_removed_taints = [];
        $arg_contexts = $formats !== [] ? StringContext::getForFormatArguments($formats, $values_in_array) : [];

        foreach ($args as $i => $arg) {
            if ($arg === $format_arg || ($format_arg === null && $i === 0) || $arg->unpack) {
                continue;
            }

            // the flows are by parameter: the values of vsprintf() are its second, even before a named format
            $param_offset = $values_in_array ? 1 : $i;
            $contexts = $arg_contexts[$param_offset] ?? [StringContext::getUnknown()];
            // the value only loses what it loses in each of its positions
            $removed_by_context = TaintKind::ALL;
            $position_removed_by_context = TaintKind::ALL;

            foreach ($contexts as $arg_context) {
                $removed_by_context &= $arg_context->getRemovedTaints();
                $position_removed_by_context &= $arg_context->getPositionRemovedTaints();
            }

            $removed_by_format = $arg_removed_taints[$i] ?? 0;
            unset($arg_removed_taints[$i]);
            $arg_removed_taints[$param_offset] = $removed_by_format | $removed_by_context;
            $arg_position_removed_taints[$param_offset] = ($arg_position_removed_taints[$param_offset] ?? 0)
                | $position_removed_by_context;

            if (array_any($contexts, static fn(StringContext $context): bool => $context->getSinkTaints() !== 0)) {
                // the node of the argument has what the string an object converts to has
                $argument_node = self::addArgumentNode(
                    $function_storage,
                    $graph,
                    $function_id,
                    $param_offset,
                    $specialization_location,
                );

                ConcatAnalyzer::addPositionSinks(
                    $statements_analyzer,
                    $contexts,
                    [$argument_node->id => $argument_node],
                    $removed_by_format,
                    new CodeLocation($statements_analyzer, $arg->value),
                );
            }
        }

        return [$arg_removed_taints, $position_removed_taints, $arg_position_removed_taints, $arg_restored_taints];
    }

    /**
     * For a call decoding what an encoder just returned (see DecodingCalls::getUndoneEncoding()), what the decoder
     * gives back is what the string given to the encoder has, whatever the encoder removed: it flows from there, and
     * the string decoded gives the rest
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return bool false for any other call
     */
    private static function taintUndoneEncoding(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        FunctionLikeStorage $function_storage,
        string $function_id,
        array $args,
        ?CodeLocation $specialization_location,
        DataFlowNode $function_call_node,
        int $removed_taints,
        int $added_taints,
    ): bool {
        $encoding = DecodingCalls::getUndoneEncoding($statements_analyzer, $function_id, $args);

        if ($encoding === null) {
            return false;
        }

        [$encoder_id, $encoder_call] = $encoding;
        $codebase = $statements_analyzer->codebase;
        $encoder_storage = $codebase->functions->getStorage($statements_analyzer, $encoder_id);
        $encoder_location = new CodeLocation($statements_analyzer, $encoder_call);

        $path_type = DecodingCalls::getPathType($statements_analyzer, $function_id, $args, $function_storage->params)
            ?? DecodingCalls::getDeclaredPathType($function_id, 'arg');
        $given_back_taints = DataFlowGraph::DECODED_TAINTS[$path_type] ?? TaintKind::ALL;

        $graph->addPath(
            DataFlowNode::getForMethodArgument(
                $encoder_id,
                0,
                $encoder_storage,
                TaintFlowGraph::isCallSpecialized($graph, $codebase, $encoder_storage, $encoder_location)
                    ? $encoder_location
                    : null,
            ),
            $function_call_node,
            'arg',
            $added_taints | $function_storage->added_taints,
            ~$given_back_taints | $removed_taints,
        );

        self::taintUsingFlows(
            $function_storage,
            $graph,
            $function_id,
            $args,
            $specialization_location,
            $function_call_node,
            $codebase->getInputTaints(),
            $removed_taints,
            $added_taints,
            [$given_back_taints],
            call_path_type: 'arg',
        );

        return true;
    }

    /**
     * The taints the values of a sprintf() or printf() call can't have once formatted with any of $formats: those of
     * a number, for the values they only format as numbers (or not at all). With $values_in_array, $args are the
     * format and the array of the values (vsprintf(), vprintf()), which holds those of every conversion.
     *
     * @param list<string> $formats
     * @param array<PhpParser\Node\Arg> $args
     * @param int $input_taints the taints of user input (see Codebase::getInputTaints())
     * @return array<int, int> by index in $args
     * @psalm-mutation-free
     */
    public static function getTaintsRemovedBySprintfFormats(
        array $formats,
        array $args,
        int $input_taints,
        bool $values_in_array = false,
    ): array {
        $string_args = self::getArgsSprintfFormatsAsStrings($formats);

        if ($string_args === null) {
            return [];
        }

        $removed_taints = [];

        foreach (array_values($args) as $i => $arg) {
            if ($arg->unpack) {
                return [];
            }

            if ($values_in_array) {
                if (($arg->name ? $arg->name->name === 'values' : $i === 1) && $string_args === []) {
                    $removed_taints[$i] = $input_taints & ~TaintKind::NUMERIC_ONLY;
                }

                continue;
            }

            if ($arg->name) {
                return [];
            }

            if ($i !== 0 && !isset($string_args[$i])) {
                $removed_taints[$i] = $input_taints & ~TaintKind::NUMERIC_ONLY;
            }
        }

        return $removed_taints;
    }

    /**
     * The argument of the `format` parameter of a sprintf() family call, whose $args start at the format
     *
     * @param array<PhpParser\Node\Arg> $args
     * @psalm-mutation-free
     */
    public static function getSprintfFormatArg(array $args): ?PhpParser\Node\Arg
    {
        foreach ($args as $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name && $arg->name->name === 'format') {
                return $arg;
            }
        }

        $first_arg = array_values($args)[0] ?? null;

        return $first_arg && !$first_arg->name ? $first_arg : null;
    }

    /**
     * The positions (from 1) of the values any of $formats formats as strings (`%s`, `%c`), or null when they can't
     * be told (a `*` width or precision, an invalid conversion)
     *
     * @param list<string> $formats
     * @return array<int, true>|null
     * @psalm-pure
     */
    public static function getArgsSprintfFormatsAsStrings(array $formats): ?array
    {
        $string_args = [];

        foreach ($formats as $format) {
            preg_match_all(
                '~%(?:(\d+)\$)?(?:[-+ 0]|\'.)*\d*(?:\.\d*)?([bcdeEfFgGhHosuxX%])?~s',
                $format,
                $matches,
                PREG_SET_ORDER,
            );

            $next_arg = 1;

            foreach ($matches as $match) {
                $specifier = $match[2] ?? '';

                if ($specifier === '%') {
                    continue;
                }

                // `*` width or precision, taken from an argument, or an invalid conversion
                if ($specifier === '') {
                    return null;
                }

                $position = $match[1] ?? '';
                $arg = $position === '' ? $next_arg++ : (int) $position;

                if ($specifier === 'c' || $specifier === 's') {
                    $string_args[$arg] = true;
                }
            }
        }

        return $string_args;
    }

    /**
     * The position (from 1) of the value all of $formats format first, as it is (`%s`, `%2$s`), or null if none
     *
     * @param list<string> $formats
     * @psalm-pure
     */
    private static function getArgSprintfFormatsStartWith(array $formats): ?int
    {
        $starting_arg = null;

        foreach ($formats as $format) {
            if (preg_match('~^(?:[^%]|%%)*+%(?:(\d+)\$)?s~', $format, $matches) !== 1) {
                return null;
            }

            $arg = (int) ($matches[1] ?? 1);

            if ($starting_arg !== null && $starting_arg !== $arg) {
                return null;
            }

            $starting_arg = $arg;
        }

        return $starting_arg;
    }

    /**
     * The paths of the elements of a list implode() is given, and the taints they give back (see TaintShadows): nothing
     * is before the first one, and what is before the second one may be known. None if its elements aren't known.
     *
     * @param array<PhpParser\Node\Arg> $args
     * @return array<string, int>
     * @psalm-capabilities read-props
     */
    private static function getImplodedListFlows(StatementsAnalyzer $statements_analyzer, array $args): array
    {
        $args = array_values($args);

        if (count($args) !== 2 || array_any(
            $args,
            static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack || $arg->name !== null,
        )) {
            return [];
        }

        $list_type = $statements_analyzer->node_data->getType($args[1]->value);
        $list = $list_type && $list_type->isSingleAtomic() ? $list_type->getSingleAtomic() : null;

        if (!$list instanceof TKeyedArray
            || !$list->is_list
            || $list->fallback_params !== null
            || count($list->properties) > self::MAX_IMPLODED_ELEMENTS
            || array_any($list->properties, static fn(Union $property): bool => $property->possibly_undefined)
        ) {
            return [];
        }

        $flows = ["arrayvalue-fetch-'0'" => 0];
        $count = count($list->properties);

        if ($count > 1) {
            $first_type = $list->properties[0] ?? null;
            $separator_type = $statements_analyzer->node_data->getType($args[0]->value);

            $starts = $first_type && $first_type->allStringLiterals() && !$first_type->isFromTypeVariable()
                ? ConcatAnalyzer::concatLiterals(
                    ConcatAnalyzer::getLiteralValues($first_type),
                    ConcatAnalyzer::getLiteralPrefixes($statements_analyzer, $args[0]->value),
                )
                : null;

            $other_keys = "'" . implode("'|'", range(1, $count - 1)) . "'";
            $flows['arrayvalue-fetch-' . $other_keys] = TaintShadows::restoredBy(
                $starts ?? [],
                $count === 2
                    && $separator_type
                    && $separator_type->allStringLiterals()
                    && !$separator_type->isFromTypeVariable(),
            );
        }

        return $flows;
    }

    /**
     * The parameters of builtins whose taints the return value holds as they are given, though the builtin escapes
     * those of its other parameters: http_build_query() encodes the keys and values of $data, but neither the prefix
     * it adds to numeric keys nor the separator.
     */
    private const UNESCAPED_RETURN_FLOWS = [
        'http_build_query' => ['numeric_prefix' => true, 'arg_separator' => true],
    ];

    /** As many as the keys a path can tell (see ArrayFetchAnalyzer::getFetchedKeys()), and the first one */
    private const MAX_IMPLODED_ELEMENTS = 9;

    /**
     * The builtins returning the strings given to them, or one of them, with the start they had: one changing the case
     * of letters, escaping characters as longer text, removing some at the end, or returning a value of an array or
     * one of its keys, and the constructors of the containers and iterators giving back what they are built from as it
     * is. A value after a literal start fixing the server of a URL is still after it in what they return (see
     * TaintShadows).
     */
    private const START_KEEPING_FLOWS = [
        'strtolower' => true,
        'strtoupper' => true,
        'mb_strtolower' => true,
        'mb_strtoupper' => true,
        'mb_convert_case' => true,
        'mb_lcfirst' => true,
        'mb_ucfirst' => true,
        'ucfirst' => true,
        'lcfirst' => true,
        'ucwords' => true,
        'htmlspecialchars' => true,
        'htmlentities' => true,
        'str_repeat' => true,
        'strval' => true,
        'array_change_key_case' => true,
        'array_chunk' => true,
        'array_column' => true,
        'array_combine' => true,
        'array_count_values' => true,
        'array_diff' => true,
        'array_diff_assoc' => true,
        'array_diff_key' => true,
        'array_diff_uassoc' => true,
        'array_diff_ukey' => true,
        'array_fill' => true,
        'array_fill_keys' => true,
        'array_filter' => true,
        'array_find' => true,
        'array_find_key' => true,
        'array_first' => true,
        'array_flip' => true,
        'array_intersect' => true,
        'array_intersect_assoc' => true,
        'array_intersect_key' => true,
        'array_intersect_uassoc' => true,
        'array_intersect_ukey' => true,
        'array_key_first' => true,
        'array_key_last' => true,
        'array_keys' => true,
        'array_last' => true,
        'array_merge' => true,
        'array_merge_recursive' => true,
        'array_pad' => true,
        'array_pop' => true,
        'array_rand' => true,
        'array_replace' => true,
        'array_replace_recursive' => true,
        'array_reverse' => true,
        'array_search' => true,
        'array_shift' => true,
        'array_slice' => true,
        'array_splice' => true,
        'array_udiff' => true,
        'array_udiff_assoc' => true,
        'array_udiff_uassoc' => true,
        'array_uintersect' => true,
        'array_uintersect_assoc' => true,
        'array_uintersect_uassoc' => true,
        'array_unique' => true,
        'array_values' => true,
        'current' => true,
        'end' => true,
        'get_object_vars' => true,
        'iterator_to_array' => true,
        'key' => true,
        'max' => true,
        'min' => true,
        'next' => true,
        'pos' => true,
        'prev' => true,
        'reset' => true,
        'arrayiterator::__construct' => true,
        'arrayobject::__construct' => true,
        'cachingiterator::__construct' => true,
        'callbackfilteriterator::__construct' => true,
        'filteriterator::__construct' => true,
        'infiniteiterator::__construct' => true,
        'iteratoriterator::__construct' => true,
        'limititerator::__construct' => true,
        'norewinditerator::__construct' => true,
        'parentiterator::__construct' => true,
        'recursivearrayiterator::__construct' => true,
        'recursivecachingiterator::__construct' => true,
        'recursivecallbackfilteriterator::__construct' => true,
        'recursivefilteriterator::__construct' => true,
        'recursiveiteratoriterator::__construct' => true,
    ];

    /**
     * The builtins keeping the start of the string as START_KEEPING_FLOWS do, but removing characters at its end
     */
    private const END_CUTTING_FLOWS = [
        'rtrim' => true,
        'chop' => true,
        'mb_rtrim' => true,
    ];

    /**
     * The other builtins returning only characters of the string they are given, cut or reordered: they don't decode
     * what was encoded as base64url (see TaintShadows::ENCODED)
     */
    private const CHARACTER_KEEPING_FLOWS = [
        'explode' => true,
        'ltrim' => true,
        'str_split' => true,
        'strrev' => true,
        'substr' => true,
        'trim' => true,
    ];

    /**
     * The filters filter_var() gives the value back with as it is, but for whitespace around it
     */
    private const START_KEEPING_FILTERS = [
        'FILTER_DEFAULT' => true,
        'FILTER_UNSAFE_RAW' => true,
        'FILTER_VALIDATE_REGEXP' => true,
        'FILTER_VALIDATE_URL' => true,
    ];

    /**
     * The builtins passing their callables the values given to them as they are, and returning what the callables
     * return as it is
     */
    private const START_KEEPING_CALLABLE_FLOWS = [
        'array_diff_uassoc' => true,
        'array_diff_ukey' => true,
        'array_intersect_uassoc' => true,
        'array_intersect_ukey' => true,
        'array_reduce' => true,
        'array_udiff' => true,
        'array_udiff_assoc' => true,
        'array_udiff_uassoc' => true,
        'array_uintersect' => true,
        'array_uintersect_assoc' => true,
        'array_uintersect_uassoc' => true,
        'array_walk' => true,
        'array_walk_recursive' => true,
        'arrayiterator::uasort' => true,
        'arrayiterator::uksort' => true,
        'arrayobject::uasort' => true,
        'arrayobject::uksort' => true,
        'call_user_func' => true,
        'call_user_func_array' => true,
        'callbackfilteriterator::__construct' => true,
        'fiber::__construct' => true,
        'fiber::start' => true,
        'forward_static_call' => true,
        'forward_static_call_array' => true,
        'iterator_apply' => true,
        'recursivecallbackfilteriterator::__construct' => true,
        'register_shutdown_function' => true,
        'register_tick_function' => true,
        'uasort' => true,
        'uksort' => true,
        'usort' => true,
    ];

    /**
     * The builtins putting text before some of the strings given to them, without cutting them (see getRestoredTaints()
     * for sprintf() and vsprintf(), whose precision may)
     */
    private const TEXT_PREPENDING_FLOWS = [
        'implode' => true,
        'join' => true,
    ];

    /**
     * @param array<int, PhpParser\Node\Arg> $args
     * @param int $input_taints the taints of user input (see Codebase::getInputTaints())
     * @param array<int, int> $arg_removed_taints the taints removed from the flows of some of $args only, by index
     * @param array<int, int> $arg_position_removed_taints the taints the place of some of $args in the string returned
     *   removes from them, by index (see TaintShadows)
     * @param int $position_removed_taints the taints the place of the values in the string returned removes from all
     *   of them (see TaintShadows)
     * @param array<int, int> $arg_restored_taints the taints the flows of some of $args get back of their shadows, by
     *   index
     * @param array<string, int> $element_flows for an array whose elements are known, the taints each of the paths of
     *   some of them gives back
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function taintUsingFlows(
        FunctionLikeStorage $function_storage,
        TaintFlowGraph $graph,
        string $function_id,
        array $args,
        ?CodeLocation $specialization_location,
        DataFlowNode $function_call_node,
        int $input_taints,
        int $removed_taints,
        int $added_taints = 0,
        array $arg_removed_taints = [],
        int $position_removed_taints = 0,
        array $arg_position_removed_taints = [],
        array $arg_restored_taints = [],
        array $element_flows = [],
        ?string $call_path_type = null,
    ): void {
        foreach ($function_storage->return_source_params as $i => $path_type) {
            $arg_indices = self::callableArgIndices($function_storage->params, $args, $i);

            // the node of an argument is that of its parameter, unless it is one of those a variadic one is given
            if (!$function_storage->params[$i]->is_variadic) {
                $arg_indices = $arg_indices === [] ? [] : [$i];
            }

            if ($path_type === 'arrayvalue-fetch' && $element_flows !== [] && $specialization_location) {
                foreach ($element_flows as $element_path_type => $restored_taints) {
                    // two paths between the same nodes are one
                    $element_node = DataFlowNode::getForAssignment(
                        $function_call_node->id . ' ' . $element_path_type,
                        $specialization_location,
                    );
                    $graph->addNode($element_node);
                    $graph->addPath($element_node, $function_call_node, '=');

                    foreach ($arg_indices as $arg_index) {
                        self::addReturnFlow(
                            $function_storage,
                            $graph,
                            $function_id,
                            $i,
                            self::addArgumentNode(
                                $function_storage,
                                $graph,
                                $function_id,
                                $arg_index,
                                $specialization_location,
                            ),
                            $element_path_type,
                            $element_node,
                            $input_taints,
                            $removed_taints,
                            $added_taints,
                            $arg_removed_taints[$arg_index] ?? 0,
                            $position_removed_taints,
                            $restored_taints,
                        );
                    }
                }

                continue;
            }

            foreach ($arg_indices as $arg_index) {
                self::addReturnFlow(
                    $function_storage,
                    $graph,
                    $function_id,
                    $i,
                    self::addArgumentNode(
                        $function_storage,
                        $graph,
                        $function_id,
                        $arg_index,
                        $specialization_location,
                    ),
                    $call_path_type ?? $path_type,
                    $function_call_node,
                    $input_taints,
                    $removed_taints,
                    $added_taints,
                    $arg_removed_taints[$arg_index] ?? 0,
                    $position_removed_taints | ($arg_position_removed_taints[$arg_index] ?? 0),
                    $arg_restored_taints[$arg_index] ?? self::getRestoredTaints($function_id, $args),
                );
            }
        }
    }

    /**
     * Like taintUsingFlows(), for a call whose arguments go into the nodes of the parameters taking them, those
     * of $given_params (see TaintedCall): each `@psalm-flow` from one of them is a path from its node.
     *
     * @param list<int> $given_params the offsets of the parameters given an argument
     * @param int $input_taints the taints of user input (see Codebase::getInputTaints())
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function taintUsingParamFlows(
        FunctionLikeStorage $function_storage,
        TaintFlowGraph $graph,
        string $function_id,
        array $given_params,
        ?CodeLocation $specialization_location,
        DataFlowNode $function_call_node,
        int $input_taints,
        int $removed_taints,
        ?string $call_path_type = null,
    ): void {
        foreach ($function_storage->return_source_params as $i => $path_type) {
            if (in_array($i, $given_params, true)) {
                self::addReturnFlow(
                    $function_storage,
                    $graph,
                    $function_id,
                    $i,
                    self::addArgumentNode($function_storage, $graph, $function_id, $i, $specialization_location),
                    $call_path_type ?? $path_type,
                    $function_call_node,
                    $input_taints,
                    $removed_taints,
                );
            }
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function addArgumentNode(
        FunctionLikeStorage $function_storage,
        TaintFlowGraph $graph,
        string $function_id,
        int $arg_index,
        ?CodeLocation $specialization_location,
    ): DataFlowNode {
        $argument_node = DataFlowNode::getForMethodArgument(
            $function_id,
            $arg_index,
            $function_storage,
            $specialization_location,
        );
        $graph->addNode($argument_node);

        return $argument_node;
    }

    /**
     * The path of a `@psalm-flow` of the parameter at $param_offset from the node $argument_node of its argument
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function addReturnFlow(
        FunctionLikeStorage $function_storage,
        TaintFlowGraph $graph,
        string $function_id,
        int $param_offset,
        DataFlowNode $argument_node,
        string $path_type,
        DataFlowNode $function_call_node,
        int $input_taints,
        int $removed_taints,
        int $added_taints = 0,
        int $arg_removed_taints = 0,
        int $position_removed_taints = 0,
        int $restored_taints = TaintShadows::ALL,
    ): void {
        $param_name = $function_storage->params[$param_offset]->name;
        $path_removed_taints = isset(self::UNESCAPED_RETURN_FLOWS[$function_id][$param_name])
            ? $removed_taints & ~$function_storage->removed_taints
            : $removed_taints;

        if (DecodingCalls::isHarmlessEncoder($function_id)) {
            $added_taints |= TaintKind::ENCODED_INPUT;
            $path_removed_taints |= $input_taints | TaintShadows::of($input_taints);
        }

        $graph->addPath(
            $argument_node,
            $function_call_node,
            $path_type,
            $added_taints | $function_storage->added_taints,
            // what the native return type cannot hold, since PHP enforces it
            $path_removed_taints
                | ($function_storage->signature_return_type?->getTaintsToRemove($input_taints) ?? 0)
                | $arg_removed_taints,
            $position_removed_taints,
            $restored_taints,
        );
    }

    /**
     * The taints the flows through a `@psalm-flow` of $function_id get back of the shadows they have (see
     * TaintShadows): what follows a URL start can choose its server again once a builtin cuts the string, or puts
     * text before it. trim(), ltrim() and their multibyte versions keep the start of a URL when they only remove
     * whitespace: a URL start doesn't begin with any. So does filter_var() when its filter only validates the value,
     * and str_replace() when it replaces whitespace (see isStartKeepingReplacement()).
     *
     * What is left of a value a pattern kept from being a `..` segment of a URL path while it was whole can be one
     * once a builtin removes some of its characters, though it keeps the start (rtrim(), the precision of sprintf()):
     * these flows get `url_path` back (see PatternCharacters::getTaintsRemovedWhileWhole()). Whitespace isn't one of
     * the characters of such a value, so trim() removes none of them, nor does a trim of a literal list of other
     * characters (see isWholeKeepingTrim()).
     *
     * Those only cutting the string don't give back what its encoding as base64url removed (see
     * CHARACTER_KEEPING_FLOWS).
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-mutation-free
     */
    public static function getRestoredTaints(string $function_id, array $args): int
    {
        $function_id = strtolower($function_id);

        if (isset(self::END_CUTTING_FLOWS[$function_id])) {
            return self::isWholeKeepingTrim($args) ? 0 : TaintKind::SHADOW_URL_PATH;
        }

        if (isset(self::START_KEEPING_FLOWS[$function_id])
            || (in_array($function_id, ['trim', 'ltrim', 'mb_trim', 'mb_ltrim'], true)
                && count($args) === 1
                && !reset($args)->unpack)
            || ($function_id === 'filter_var' && self::isStartKeepingFilter(array_values($args)))
            || ($function_id === 'str_replace' && self::isStartKeepingReplacement(array_values($args)))
        ) {
            return 0;
        }

        if (in_array($function_id, ['trim', 'ltrim', 'mb_trim', 'mb_ltrim'], true) && self::isWholeKeepingTrim($args)) {
            return TaintShadows::ALL & ~TaintKind::SHADOW_URL_PATH & ~TaintShadows::ENCODED;
        }

        if (isset(self::CHARACTER_KEEPING_FLOWS[$function_id])) {
            return TaintShadows::ALL & ~TaintShadows::ENCODED;
        }

        // browsers drop the tabs and line breaks in a URL themselves, and what a URL start fixes is read without them
        // (see ConcatAnalyzer::getTaintsRemovedAfterUrlOrigin()): removing them keeps it. They may be in a value a
        // pattern let through, though, which can be a `..` segment without them
        if ($function_id === 'str_replace' && self::isLineBreakRemoval(array_values($args))) {
            return TaintKind::SHADOW_URL_PATH;
        }

        if ($function_id === 'sprintf' || $function_id === 'vsprintf') {
            return TaintShadows::BEFORE_VALUE | TaintKind::SHADOW_URL_PATH;
        }

        return isset(self::TEXT_PREPENDING_FLOWS[$function_id]) ? TaintShadows::BEFORE_VALUE : TaintShadows::ALL;
    }

    /**
     * Whether any of the sprintf() formats has a precision, which cuts the end of the value formatted, or a `%` that
     * starts no conversion specification PHP understands. A specification is `%`, an argument number (`1$`), flags
     * (`-`, `+`, space, `0`, or `'` and any byte to pad with), a width, a precision (`.` and maybe digits) and a
     * conversion letter.
     *
     * @param list<string> $formats
     * @psalm-pure
     */
    private static function hasSprintfPrecision(array $formats): bool
    {
        foreach ($formats as $format) {
            preg_match_all('/%(?:%|(?:\\d+\\$)?(?:[-+ 0]|\'.)*\\d*(\\.\\d*)?[a-zA-Z]|)/s', $format, $matches);

            foreach ($matches[0] ?? [] as $i => $specification) {
                if ($specification === '%' || ($matches[1][$i] ?? '') !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a trim function given $args removes only whitespace, or only characters that a value a pattern kept from
     * being a `..` segment while whole doesn't hold (see PatternCharacters::getTaintsRemovedWhileWhole()), nor `?` or
     * `#`, which a value after a literal one stays after (see TaintShadows): it can't cut such a value, so it stays
     * whole
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-mutation-free
     */
    private static function isWholeKeepingTrim(array $args): bool
    {
        $args = array_values($args);

        if (count($args) === 1) {
            return !$args[0]->unpack;
        }

        if (count($args) !== 2 || $args[0]->unpack || $args[1]->unpack || $args[1]->name !== null) {
            return false;
        }

        $characters = $args[1]->value;

        // `.` is also the range operator of the list (`a..z`)
        return $characters instanceof PhpParser\Node\Scalar\String_
            && strpbrk($characters->value, PatternCharacters::URL_SEGMENT_CHARACTERS . '.?#') === false;
    }

    /**
     * @param list<PhpParser\Node\Arg> $args the arguments given to filter_var()
     * @psalm-mutation-free
     */
    private static function isStartKeepingFilter(array $args): bool
    {
        if (!isset($args[0]) || $args[0]->unpack || $args[0]->name) {
            return false;
        }

        $filter = $args[1] ?? null;

        return $filter === null
            || (!$filter->unpack
                && ($filter->name === null || $filter->name->name === 'filter')
                && $filter->value instanceof PhpParser\Node\Expr\ConstFetch
                && isset(self::START_KEEPING_FILTERS[$filter->value->name->name]));
    }

    /**
     * Whether str_replace() only replaces whitespace, which the scheme and the host of a URL start have none of, with
     * text that can't choose a server: none that is empty, which would join what is around the whitespace (`/ /`), nor
     * a slash, nor what browsers skip
     *
     * @param list<PhpParser\Node\Arg> $args the arguments given to str_replace()
     * @psalm-mutation-free
     */
    private static function isStartKeepingReplacement(array $args): bool
    {
        if (count($args) < 3) {
            return false;
        }

        foreach ($args as $arg) {
            if ($arg->unpack || $arg->name !== null) {
                return false;
            }
        }

        return self::areLiteralStrings($args[0]->value, '/\A\s+\z/')
            && $args[1]->value instanceof PhpParser\Node\Scalar\String_
            && preg_match('/\A[A-Za-z0-9%+_-]+\z/', $args[1]->value->value) === 1;
    }

    /**
     * Whether str_replace() only removes tabs and line breaks
     *
     * @param list<PhpParser\Node\Arg> $args the arguments given to str_replace()
     * @psalm-mutation-free
     */
    private static function isLineBreakRemoval(array $args): bool
    {
        if (count($args) !== 3 || array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack
            || $arg->name !== null)
        ) {
            return false;
        }

        return self::areLiteralStrings($args[0]->value, '/\A[\t\n\r]+\z/')
            && $args[1]->value instanceof PhpParser\Node\Scalar\String_
            && $args[1]->value->value === '';
    }

    /**
     * Whether an expression is a string, or an array of strings, written in the code that match a pattern
     *
     * @param non-empty-string $pattern
     * @psalm-mutation-free
     */
    private static function areLiteralStrings(PhpParser\Node\Expr $expr, string $pattern): bool
    {
        if ($expr instanceof PhpParser\Node\Scalar\String_) {
            return preg_match($pattern, $expr->value) === 1;
        }

        return $expr instanceof PhpParser\Node\Expr\Array_ && array_all(
            $expr->items,
            static fn(PhpParser\Node\ArrayItem $item): bool => !$item->unpack
                && $item->value instanceof PhpParser\Node\Scalar\String_
                && preg_match($pattern, $item->value->value) === 1,
        );
    }

    /**
     * `@psalm-flow ($compute()) -> return`: what a call returns holds what the callables given to these parameters
     * return, which taintCallablePassedToParam() connects to the node of the calls of the parameter
     *
     * @param string $cased_function_id the function called, or the callable invoked
     * @param ?MethodIdentifier $method_id the method called, whose callable parameters are keyed by its body
     */
    public static function taintUsingCallableFlows(
        Codebase $codebase,
        FunctionLikeStorage $function_storage,
        TaintFlowGraph $graph,
        string $cased_function_id,
        ?MethodIdentifier $method_id,
        ?CodeLocation $specialization_location,
        DataFlowNode $function_call_node,
        int $removed_taints,
        int $added_taints = 0,
    ): void {
        foreach ($function_storage->return_source_callable_params as $i => $path_type) {
            $callable_return_node = self::getCallableParamReturnNode(
                $codebase,
                $function_storage,
                $cased_function_id,
                $method_id,
                $i,
                $specialization_location,
            );
            $graph->addNode($callable_return_node);

            $graph->addPath(
                $callable_return_node,
                $function_call_node,
                $path_type,
                $added_taints | $function_storage->added_taints,
                // what the native return type cannot hold, since PHP enforces it
                $removed_taints
                    | ($function_storage->signature_return_type?->getTaintsToRemove($codebase->getInputTaints()) ?? 0),
                0,
                self::getTaintsRestoredByCallableFlows($cased_function_id),
            );
        }
    }

    /**
     * The taints what a function-like passes to its callables, and what it returns of what they return, gets back of
     * its shadows (see TaintShadows): preg_replace_callback() passes the parts of the subject a pattern matches, and
     * puts what the callback returns after a part of it
     *
     * @psalm-pure
     */
    private static function getTaintsRestoredByCallableFlows(string $cased_function_id): int
    {
        return isset(self::START_KEEPING_CALLABLE_FLOWS[strtolower($cased_function_id)]) ? 0 : TaintShadows::ALL;
    }

    /**
     * What the calls of the callable parameter at $param_offset give in the body of the function-like called: what the
     * callables given to it return (see taintCallablePassedToParam())
     *
     * @param string $cased_function_id the function called, or the callable invoked
     * @param ?MethodIdentifier $method_id the method called, whose callable parameters are keyed by its body
     * @psalm-capabilities read-props
     */
    public static function getCallableParamReturnNode(
        Codebase $codebase,
        FunctionLikeStorage $function_storage,
        string $cased_function_id,
        ?MethodIdentifier $method_id,
        int $param_offset,
        ?CodeLocation $specialization_location,
    ): DataFlowNode {
        $callable_param_method_id = $cased_function_id;
        $callable_param_storage = $function_storage;

        // keyed as the body of the method keys its callable parameters (see ArgumentAnalyzer)
        $declaring_method_id = $method_id ? $codebase->methods->getDeclaringMethodId($method_id) : null;
        if ($method_id && $declaring_method_id) {
            $callable_param_method_id = FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $method_id);
            $callable_param_storage = $codebase->methods->getStorage($declaring_method_id);
        }

        return DataFlowNode::getForCallableParamReturn(
            $callable_param_method_id,
            DataFlowNode::getParameterOffset(
                $callable_param_storage,
                $function_storage->params[$param_offset],
                $param_offset,
            ),
            $callable_param_storage,
            $specialization_location,
        );
    }

    /**
     * @param int $input_taints the taints of user input (see Codebase::getInputTaints())
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function taintUsingStorage(
        FunctionLikeStorage $function_storage,
        TaintFlowGraph $graph,
        DataFlowNode $function_call_node,
        int $input_taints,
    ): void {
        // Docblock-defined taints should override inherited; what `@psalm-taint-unescape` adds back only taints what
        // flows into the return
        $added_taints = $function_storage->taint_source_types ?: $function_storage->returned_taints;

        if ($added_taints === 0 && $function_storage->taint_source_keys === []) {
            return;
        }

        // a source can only return taints its native return type can hold: a `string` is never a NoSQL query
        $removed_taints = $function_storage->removed_taints
            | ($function_storage->signature_return_type?->getTaintsToRemove($input_taints) ?? 0);
        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0) {
            $graph->addSource($function_call_node->setTaints($taints));
        }

        self::addReturnKeySources($function_storage, $graph, $function_call_node, $removed_taints);
    }

    /**
     * Adds the sources of the taints a function-like returns under keys (`@psalm-taint-source input return['key']`),
     * leading into its return node $return_node under those keys
     *
     * @param int $removed_taints the taints it can't return, as for a source of the whole return
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function addReturnKeySources(
        FunctionLikeStorage $function_storage,
        TaintFlowGraph $graph,
        DataFlowNode $return_node,
        int $removed_taints,
    ): void {
        foreach ($function_storage->taint_source_keys as [$keys, $taints]) {
            $taints &= ~$removed_taints;
            if ($taints === 0) {
                continue;
            }

            // a node for each key, outermost first, with a path to the node of the array holding it
            $parent = $return_node;
            $prefix = [];
            foreach ($keys as $i => $key) {
                $prefix[] = $key;
                $is_source = $i === count($keys) - 1;
                $node = DataFlowNode::getForReturnKey($return_node, $prefix, $is_source ? $taints : 0);
                if ($is_source) {
                    $graph->addSource($node);
                }

                $graph->addNode($node);
                $graph->addPath($node, $parent, 'arrayvalue-assignment-\'' . $key . '\'');
                $parent = $node;
            }
        }
    }

    /**
     * The characters simpleExclusion() lets a negated class keep, which a preg_replace() replacement can also add
     */
    private const SIMPLE_REPLACEMENT_CHARACTERS
        = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-|:#. ()[]' . " \t\n\r\x0B\x0C";

    /**
     * @psalm-pure
     */
    private static function simpleExclusion(string $pattern, string $escape_char): bool
    {
        return preg_match(
            '~\A(?:\\\\(?:[.()[\]sw]|' . preg_quote($escape_char, '~') . ')|[_|:#. -](?!-)|a-[zZ]|A-Z|0-9)*+\z~',
            $pattern,
        ) === 1;
    }

    /**
     * The closure of a first-class callable of a function: generic, as `Closure<T>(T): T` is, if the function
     * declares templates its signature can keep, else with the bounds of those templates
     *
     * @param TClosure $closure the closure with the bounds of the templates
     */
    private static function getFirstClassCallable(
        Codebase $codebase,
        TClosure $closure,
        ?FunctionLikeStorage $storage,
    ): TClosure {
        if ($storage === null || $storage->template_types === null || $storage->template_types === []) {
            return $closure;
        }

        foreach ($storage->template_types as $template_name => $bounds) {
            foreach ($bounds as $bound) {
                // the templates of its purity, and those a call gives a value of its own
                if (Capabilities::isPurityType($bound)
                    || str_starts_with($template_name, 'TGeneratedFromParam')
                    || in_array($template_name, ['TFunctionArgCount', 'TPhpMajorVersion', 'TPhpVersionId'], true)
                ) {
                    return $closure;
                }
            }
        }

        $expand = static fn(Union $type): Union => TypeExpander::expandUnion(
            $codebase,
            $type,
            null,
            null,
            null,
            true,
            true,
        );
        $params = [];
        $types = [];

        foreach ($storage->params as $param) {
            if ($param->type) {
                $types[] = $type = $expand($param->type);
                $param = $param->setType($type);
            }

            $params[] = $param;
        }

        $return_type = $storage->return_type ? $expand($storage->return_type) : null;

        if ($return_type) {
            $types[] = $return_type;
        }

        // a type computed from the templates, as a conditional one, keeps the bounds
        if ((new ContainsTemplateExpressionVisitor())->isInAny($types)) {
            return $closure;
        }

        return CallableTemplates::bind(
            $codebase,
            new TClosure($params, $return_type, $closure->purity, callable_id: $closure->callable_id),
            $storage,
        );
    }
}
