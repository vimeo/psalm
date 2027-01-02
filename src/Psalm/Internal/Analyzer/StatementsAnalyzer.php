<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use InvalidArgumentException;
use Override;
use PhpParser;
use PhpParser\Comment\Doc;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\Statements\Block\BranchWrites;
use Psalm\Internal\Analyzer\Statements\Block\DoAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\ForAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\ForeachAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElseAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\SwitchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\TryAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\WhileAnalyzer;
use Psalm\Internal\Analyzer\Statements\BreakAnalyzer;
use Psalm\Internal\Analyzer\Statements\ContinueAnalyzer;
use Psalm\Internal\Analyzer\Statements\DeclareAnalyzer;
use Psalm\Internal\Analyzer\Statements\EchoAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ClassConstAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\DestructorAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\Statements\ReturnAnalyzer;
use Psalm\Internal\Analyzer\Statements\StaticAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnsetAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnusedAssignmentRemover;
use Psalm\Internal\Analyzer\Statements\UnusedExpressionAnalyzer;
use Psalm\Internal\Codebase\CliOutput;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\Crash\CrashContext;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\Perf;
use Psalm\Internal\PhpVisitor\ReadVariablesVisitor;
use Psalm\Internal\Provider\AddRemoveTaints\HtmlFunctionTainter;
use Psalm\Internal\Provider\AddRemoveTaints\JsonFunctionTainter;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Provider\TypeVariableResolvingNodeTypeProvider;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\CheckType;
use Psalm\Issue\ComplexFunction;
use Psalm\Issue\ComplexMethod;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\Trace;
use Psalm\Issue\UnanalyzedCode;
use Psalm\Issue\UndefinedDocblockClass;
use Psalm\Issue\UndefinedTrace;
use Psalm\Issue\UnevaluatedCode;
use Psalm\Issue\UnrecognizedStatement;
use Psalm\Issue\UnusedForeachValue;
use Psalm\Issue\UnusedVariable;
use Psalm\IssueBuffer;
use Psalm\NodeTypeProvider;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AfterStatementAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeStatementAnalysisEvent;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use Throwable;
use UnexpectedValueException;

use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_replace;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function end;
use function explode;
use function fwrite;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function preg_replace;
use function preg_split;
use function reset;
use function round;
use function spl_object_id;
use function str_starts_with;
use function strlen;
use function strrpos;
use function strspn;
use function strtolower;
use function substr;
use function trim;

use const PREG_SPLIT_NO_EMPTY;
use const STDERR;

/**
 * @internal
 * @psalm-import-type Edits from FileManipulationBuffer
 */
final class StatementsAnalyzer extends SourceAnalyzer
{
    private const PSALM_TAINTERS_FUNCTION_IDS = [
        ...HtmlFunctionTainter::FUNCTION_IDS,
        ...JsonFunctionTainter::FUNCTION_IDS,
    ];

    private readonly FileAnalyzer $file_analyzer;

    /** @var Edits|null the edits made before the issues of code for another class using the trait were dropped */
    private ?array $edits_before_another_user_of_the_trait = null;

    public readonly Codebase $codebase;

    /**
     * @var array<string, CodeLocation>
     */
    private array $all_vars = [];

    /**
     * The variables a closure of these statements captures by reference, or an array or an object holds a reference to:
     * any call may write them from then on, and read them when the value is true
     *
     * @var array<string, bool>
     */
    private array $vars_captured_by_reference = [];

    /**
     * @var array<string, int>
     */
    private array $var_branch_points = [];

    /**
     * @var array<string, FunctionAnalyzer>
     */
    private array $function_analyzers = [];

    /**
     * The assignments of variables, by the hash of their location, with the issues suppressed there: an unused variable
     * is only reported once the whole function is analysed
     *
     * @var array<string, array{string, CodeLocation, array<array-key, string>}>
     */
    private array $unused_var_locations = [];

    /**
     * @var array<string, true>
     */
    public array $byref_uses = [];

    /** Where the statement being analysed starts in the file */
    public int $statement_start = 0;

    private ?ParsedDocblock $parsed_docblock = null;

    private ?Doc $parsed_doc_comment = null;

    /**
     * The code locations whose thrown exception of a class is a value of a template, by the templates
     * (name:defining entity)
     *
     * @var array<string, array<string, array<string, true>>>
     */
    private array $thrown_template_hashes = [];

    private ?string $fake_this_class = null;

    /**
     * The statements this was last asked to analyse, as opposed to the blocks in them
     *
     * @var array<PhpParser\Node\Stmt>
     */
    private array $outermost_statements = [];

    /**
     * The source's class when this analyzer is built. An enclosing analyzer's later `setFQCLN()` doesn't reach it,
     * which is fine: `setFQCLN()` is only called on the analyzer of the statement being analysed.
     */
    private readonly ?string $source_fqcln;

    /**
     * Whether expressions count in the inferred-type percentage outside initialization passes: not in included files,
     * or trait methods (they are analysed once per using class). The root file is set before this analyzer is built.
     */
    private readonly bool $counts_mixed;

    public ?TaintFlowGraph $taint_flow_graph = null;
    public ?VariableUseGraph $variable_use_graph = null;
    public TaintFlowGraph|CombinedFlowGraph|VariableUseGraph|null $data_flow_graph = null;

    /**
     * Where the data flow of code suppressing TaintedInput goes when analysing taints alone:
     * nowhere, but it gets the same parent nodes as when tracking unused variables too.
     */
    private ?VariableUseGraph $discarded_flow_graph = null;

    /**
     * Where the value variables of the foreach loops are assigned
     *
     * Used to discern ordinary UnusedVariables from UnusedForeachValues
     *
     * @var array<string, array<int, true>>
     * @psalm-internal Psalm\Internal\Analyzer
     */
    public array $foreach_var_positions = [];

    /** Whether a goto of these statements jumps back to a label before it */
    private bool $has_jumps_back = false;

    /** @var array<int, array{int, Context}> the offset of the label and the context at each goto that jumps back, by offset */
    private array $jumps_back = [];

    private int $depth = 0;

    /** The file scope the outermost statements are analysed in, which the blocks nested in them are analysed in too */
    public ?Context $global_context = null;

    /** Whether the analysis stopped at a statement: the ones after it, in the blocks around it too, aren't analysed */
    public bool $analysis_stopped = false;

    /** Whether a file that is not analysed was included in the scope so far, which may have defined any variable */
    public bool $included_unanalyzed_file = false;

    /** @var array<int, PhpParser\Node> the statements and the parts of a loop the analysis stopped at, by object id */
    private array $stopping_nodes = [];

    /** The innermost of them the analysis is now stopped at */
    public ?PhpParser\Node $stopping_node = null;

    /** @var list<PhpParser\Node\Expr> the innermost expressions the analysis stopped at */
    public array $stopping_exprs = [];

    /** @var list<PhpParser\Node\Expr> the ones a plugin didn't want analysed, or the analysis to go on after */
    public array $exprs_stopped_by_plugin = [];

    /** @var array<int, PhpParser\Node\Expr> by object id */
    public array $analyzed_exprs_without_type = [];

    /** The first expression of the statement the analysis stopped at that isn't analysed */
    private ?PhpParser\Node\Expr $unanalyzed_expr = null;

    /** @var array<int, string> what the statements around it suppress */
    private array $unanalyzed_expr_suppressions = [];

    /** @var list<PhpParser\Node\Stmt> the statement the analysis stopped at and the ones after it */
    public array $unanalyzed_statements = [];

    private bool $unanalyzed_code_is_reported = false;

    /** Where the last statement whose analysis started, in a nested block too, is */
    private int $last_stmt_start = -1;

    /** @var array<int, PhpParser\Node> by object id */
    private array $unanalyzed_code = [];

    private ?ReadVariablesVisitor $read_variables = null;

    /**
     * Where the statements being analysed start: the code before them may not run them
     */
    private int $block_start = 0;

    /**
     * The assignments made before the statements being analysed that a check in them typed, by offset: the variable,
     * and whether to remove what the enclosing loops recorded too
     *
     * @var array<int, array{string, bool}>
     */
    private array $outer_mixed_assignments = [];

    /**
     * The first statement of a method guarding the instances of a class with `@psalm-cli-only-instances`, or of a
     * method only running from the command line that overrides one that may not, which has to leave the SAPI narrowed
     * to the command line (see CliOutput::checkInstanceGuard() and CliOutput::checkGuardedOverride())
     */
    public ?PhpParser\Node\Stmt $cli_instance_guard = null;

    /** Whether the context after $cli_instance_guard was narrowed to the command line */
    public bool $cli_instance_guarded = false;

    /** Whether the code is followed to collect the properties the constructor of a class initialises */
    public bool $collects_initializations = false;

    /**
     * Whether these statements are analysed in a pass that collects the calls of closure variables, or in a
     * function-like that such a pass analyses: its results are dropped
     */
    public readonly bool $collects_closure_variable_calls;

    /**
     * Tracks bounds for the type variables minted while these statements are
     * analyzed. Shared with the enclosing function-like's statements analyzer
     * (when there is one) so that constraints recorded in nested
     * function-likes reconcile with the outermost function-like's variables.
     */
    public readonly TypeVariableTracker $type_variable_tracker;

    /**
     * The view getNodeTypeProvider() hands out while `$this->node_data` is
     * the provider this analyzer was built with.
     */
    private readonly TypeVariableResolvingNodeTypeProvider $node_type_view;

    /**
     * Whether this analyzer minted its own tracker (and so is responsible for
     * reconciling it) rather than sharing an enclosing analyzer's.
     */
    public readonly bool $owns_type_variable_tracker;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        protected SourceAnalyzer $source,
        public NodeDataProvider $node_data,
        private readonly bool $root_scope,
        /**
         * The argument types of the calls of each variable holding a closure, in a pass that only collects them (see
         * ClosureVariableCalls)
         *
         * @var array<string, list<list<?Union>>>|null
         */
        public ?array $closure_variable_calls = null,
    ) {
        $this->file_path = $source->getFilePath();
        $this->file_name = $source->getFileName();
        $this->file_analyzer = $source->getFileAnalyzer();
        $this->codebase = $source->getCodebase();
        $this->source_fqcln = $source->getFQCLN();

        $function_source = $source instanceof FunctionLikeAnalyzer
            ? $source->getSource()
            : null;

        $this->collects_closure_variable_calls = $closure_variable_calls !== null
            || ($function_source instanceof self && $function_source->collects_closure_variable_calls);

        // a closure counts like the method around it
        $this->counts_mixed = $this->file_analyzer->counts_mixed
            && !$this->collects_closure_variable_calls
            && ($function_source instanceof self
                ? $function_source->counts_mixed
                : !$function_source instanceof TraitAnalyzer);

        if ($function_source instanceof self) {
            $this->type_variable_tracker = $function_source->type_variable_tracker;
            $this->owns_type_variable_tracker = false;
        } else {
            $this->type_variable_tracker = new TypeVariableTracker($this->codebase);
            $this->owns_type_variable_tracker = true;
        }

        $this->node_type_view = new TypeVariableResolvingNodeTypeProvider(
            $node_data,
            $this->type_variable_tracker,
            $this->codebase,
        );

        if ($this->codebase->taint_flow_graph
            && $root_scope
            && !$this->collects_closure_variable_calls
            && $this->codebase->config->trackTaintsInPath($this->getFilePath())
        ) {
            $this->data_flow_graph = $this->codebase->taint_flow_graph;
            $this->taint_flow_graph = $this->codebase->taint_flow_graph;
        }
        if ($this->codebase->find_unused_variables) {
            $this->data_flow_graph = (
                $source instanceof FileAnalyzer || $source instanceof NamespaceAnalyzer
                    ? $this->file_analyzer->includer_variable_use_graph
                    : null
            ) ?? new VariableUseGraph($this->taint_flow_graph);
            $this->variable_use_graph = $this->data_flow_graph;
        }
        if ($this->taint_flow_graph && $this->variable_use_graph) {
            $this->data_flow_graph = new CombinedFlowGraph($this->variable_use_graph, $this->taint_flow_graph);
        } elseif ($this->taint_flow_graph) {
            $this->discarded_flow_graph = new VariableUseGraph($this->taint_flow_graph);
        }
    }

    /**
     * Code reading every variable of the scope (an include Psalm doesn't analyze, `get_defined_vars()`) uses them all
     *
     * @param array<string, true>|null $var_ids the only variables it may read, null for any
     */
    public function markVariablesInScopeUsed(Context $context, ?array $var_ids = null): void
    {
        if ($this->data_flow_graph === null) {
            return;
        }

        $types = $var_ids !== null
            ? array_intersect_key($context->vars_in_scope, $var_ids)
            : $context->vars_in_scope;

        foreach ($types as $type) {
            foreach ($type->parent_nodes as $parent_node) {
                $this->data_flow_graph->addPath(
                    $parent_node,
                    DataFlowNode::getForVariableUse(),
                    'variable-use',
                    0,
                    TaintKind::ALL,
                );
            }
        }
    }

    /**
     * Where the top-level code of an included file ends, the code including it goes on with the variables it leaves
     */
    public function markVariablesLeftToIncludersUsed(Context $context): void
    {
        if ($this->variable_use_graph === null
            || !($this->source instanceof FileAnalyzer || $this->source instanceof NamespaceAnalyzer)
        ) {
            return;
        }

        $nodes = [];

        foreach ($context->vars_in_scope as $var_id => $type) {
            foreach ($type->parent_nodes as $node) {
                // the values the including code assigned are checked at the end of that code
                if ($node->code_location?->file_path === $this->file_path) {
                    $nodes[$var_id][] = $node;
                }
            }
        }

        // assigned in some branches only
        foreach ($this->unused_var_locations as [$var_id, $location]) {
            if (!isset($context->vars_in_scope[$var_id]) && isset($context->vars_possibly_in_scope[$var_id])) {
                $nodes[$var_id][] = DataFlowNode::getForAssignment($var_id, $location);
            }
        }

        foreach ($nodes as $var_id => $var_nodes) {
            foreach ($var_nodes as $node) {
                if ($this->variable_use_graph->isVariableUsed($node)) {
                    continue;
                }

                if (!IncluderReads::mayRead($this->codebase, $this->file_path, $var_id)) {
                    break;
                }

                $this->variable_use_graph->addPath($node, DataFlowNode::getForVariableUse(), 'variable-use');
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function getDataFlowGraphWithSuppressed(): TaintFlowGraph|CombinedFlowGraph|VariableUseGraph|null
    {
        return $this->taint_flow_graph && $this->suppressesTaints()
            ? $this->variable_use_graph ?? $this->discarded_flow_graph
            : $this->data_flow_graph;
    }

    /**
     * @psalm-mutation-free
     */
    public function getTaintFlowGraphWithSuppressed(): ?TaintFlowGraph
    {
        return $this->taint_flow_graph && !$this->suppressesTaints() ? $this->taint_flow_graph : null;
    }

    /**
     * @psalm-mutation-free
     */
    private function suppressesTaints(): bool
    {
        $suppressed_issues = $this->getSuppressedIssues();

        return $suppressed_issues && $this->codebase->config->suppressesIssueType($suppressed_issues, 'TaintedInput');
    }

    /**
     * The taints the handlers add to and remove from $expr: none without a taint graph, the only one reading them
     *
     * @return array{int, int} added, removed
     */
    public function getHandlerTaints(PhpParser\Node\ArrayItem|PhpParser\Node\Expr $expr, Context $context): array
    {
        $event_dispatcher = $this->codebase->config->eventDispatcher;

        if (!$this->taint_flow_graph
            || (!$event_dispatcher->plugins_change_taints && !$this->isCallKnownToPsalmTainters($expr))
        ) {
            return [0, 0];
        }

        $event = new AddRemoveTaintsEvent($expr, $context, $this, $this->codebase);

        return [$event_dispatcher->dispatchAddTaints($event), $event_dispatcher->dispatchRemoveTaints($event)];
    }

    private function isCallKnownToPsalmTainters(PhpParser\Node\ArrayItem|PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Expr\FuncCall
            && $expr->name instanceof PhpParser\Node\Name
            && $this->codebase->functions->getCalledFunctionAmong(
                $expr->name,
                $this,
                self::PSALM_TAINTERS_FUNCTION_IDS,
            ) !== null;
    }

    /**
     * Makes $value_type flow into $sink, which is also the source of the taints the handlers add to $expr, unless
     * TaintedInput is suppressed
     */
    public function addValueSink(
        PhpParser\Node\Expr $expr,
        Context $context,
        Union $value_type,
        DataFlowNode $sink,
        string $path_type,
    ): void {
        $taint_flow_graph = $this->getTaintFlowGraphWithSuppressed();
        if (!$taint_flow_graph) {
            return;
        }

        $taint_flow_graph->addSink($sink);

        [$added_taints, $removed_taints] = $this->getHandlerTaints($expr, $context);

        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0) {
            $taint_flow_graph->addSource($sink->setTaints($taints));
        }

        foreach ($value_type->parent_nodes as $parent_node) {
            $taint_flow_graph->addPath($parent_node, $sink, $path_type, $added_taints, $removed_taints);
        }
    }

    /**
     * Checks an array of statements for validity
     *
     * @param  array<PhpParser\Node\Stmt>   $stmts
     * @param  ?int $block_start where the code that runs before every run of the statements starts, if before them
     * @return null|false false when the analysis stopped, as a statement gives a value that isn't known (that of a
     *                    class that is missing): the issues of the code after it would be noise
     */
    public function analyze(
        array $stmts,
        Context $context,
        ?Context $global_context = null,
        ?int $block_start = null,
    ): ?bool {
        if ($stmts === []) {
            return null;
        }

        if ($this->depth === 0) {
            $this->global_context = $global_context;
            $this->outermost_statements = $stmts;
            $this->unanalyzed_code = [];
            $this->read_variables = null;
            $this->stopping_nodes = [];
            $this->resumeAnalysis();
        } elseif ($this->analysis_stopped) {
            return false;
        } else {
            $global_context ??= $this->global_context;
        }

        $this->depth++;

        $outer_block_start = $this->block_start;
        $first_stmt_start = reset($stmts)->getStartFilePos();

        if ($block_start !== null) {
            $this->block_start = $block_start;
        } elseif ($first_stmt_start >= 0) {
            $this->block_start = $first_stmt_start;
        }

        try {
            // hoist functions to the top
            $this->hoistFunctions($stmts);

            $codebase = $this->codebase;

            if ($codebase->config->hoist_constants) {
                $this->hoistConstants($stmts, $context);
            }

            $stmts = array_values($stmts);

            foreach ($stmts as $offset => $stmt) {
                if ($context->isUnreachableForThis()) {
                    break;
                }

                $this->last_stmt_start = $stmt->getStartFilePos();

                if ($stmt instanceof PhpParser\Node\Stmt\Label) {
                    $this->markJumpsBack($stmt, array_slice($stmts, $offset + 1));
                }

                $discards_issues = $this->startDiscardingIssuesOfAnotherUserOfTheTrait($context);

                try {
                    if (Perf\Collector::$enabled) {
                        $perf_start = Perf\Collector::statementStart();
                        $analysis_result = $this->analyzeStatement($stmt, $context, $global_context);
                        Perf\Collector::statementEnd($this, $stmt, $perf_start);
                    } else {
                        $analysis_result = $this->analyzeStatement($stmt, $context, $global_context);
                    }

                    if ($this->stopsAt($stmt, $analysis_result === false || $this->analysis_stopped)) {
                        $this->analysis_stopped = true;
                        $this->unanalyzed_statements = array_slice($stmts, $offset);
                        $this->addUnanalyzedCode($this->unanalyzed_statements, $context);
                        $this->unanalyzed_expr ??= $this->findUnanalyzedExpr($stmt);
                        $this->unanalyzed_expr_suppressions += self::getDocblockSuppressions($stmt);
                        $this->reportUnanalyzedCode(
                            self::getFirstStatementAfter($stmt, $this->last_stmt_start),
                            $context,
                        );
                        $this->skipStatements(array_slice($stmts, $offset + 1), $context, $global_context);

                        return false;
                    }
                } catch (Throwable $e) {
                    CrashContext::recordStatement($e, $this, $stmt);
                    throw $e;
                } finally {
                    if ($discards_issues) {
                        $this->stopDiscardingIssuesOfAnotherUserOfTheTrait();
                    }
                }

                if ($this->outer_mixed_assignments) {
                    $this->removeOuterMixedAssignments($context);
                }

                if ($stmt === $this->cli_instance_guard) {
                    $this->cli_instance_guarded = CliOutput::isNarrowedToCli($context);
                }
            }

            if ($this->root_scope
                && $this->depth === 1
                && !$context->collect_initializations
                && $codebase->find_unused_variables
                && $context->check_variables
            ) {
                if (!$context->has_returned) {
                    $this->markVariablesLeftToIncludersUsed($context);
                }

                $this->checkUnreferencedVars($stmts, $context);
            }

            return null;
        } finally {
            $this->depth--;
            $this->block_start = $outer_block_start;

            if ($this->depth === 0) {
                $this->global_context = null;
                $this->outer_mixed_assignments = [];

                if ($this->analysis_stopped && !$this->unanalyzed_code_is_reported) {
                    $this->reportUnanalyzedExpr(
                        $this->unanalyzed_expr,
                        $this->unanalyzed_expr_suppressions,
                        $context,
                    );
                }

                if ($this->unanalyzed_code !== []
                    && $this->codebase->find_unused_code
                    && !$context->collect_initializations
                ) {
                    UnanalyzedCodeReferences::add($this, $this->unanalyzed_code, $context);
                }
            }
        }
    }

    /**
     * Marks the gotos in the statements after a label, and in their blocks, that jump back to it
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     */
    private function markJumpsBack(PhpParser\Node\Stmt\Label $label, array $stmts): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Goto_ && $stmt->name->name === $label->name->name) {
                $stmt->setAttribute(ScopeAnalyzer::LABEL_OFFSET_ATTRIBUTE, $label->getStartFilePos());
                $this->has_jumps_back = true;
            }

            $this->markJumpsBack($label, self::getNestedStatements($stmt));
        }
    }

    /**
     * The code after a statement is also reached after a goto in it jumped back to a label before it: the variables
     * may hold what they were given before the goto, unless the statement assigns them again on the way to its end
     *
     * @param array<string, int> $parent_remove_vars the stamps before the statement
     * @param array<string, mixed>|null $reassigned_var_ids null for the ones $context says the statement assigned
     * @return bool whether a goto in the statement jumps back
     */
    public function addVarsOfJumpsBack(
        PhpParser\Node\Stmt $stmt,
        Context $context,
        array $parent_remove_vars,
        ?array $reassigned_var_ids = null,
    ): bool {
        $jumps_back = false;
        $start = $stmt->getStartFilePos();
        $end = $stmt->getEndFilePos();

        foreach ($this->jumps_back as $offset => [$label_offset, $jump_context]) {
            if ($offset < $start || $offset > $end || $label_offset > $start) {
                continue;
            }

            $jumps_back = true;
            $reassigned_var_ids ??= array_filter(
                $context->assigned_var_ids,
                static fn(int $assigned_at): bool => $assigned_at >= $start && $assigned_at <= $end,
            );

            foreach ($context->getItemsForgottenIn($jump_context, $parent_remove_vars) as $var_id) {
                if (!BranchWrites::isItemOfAny($var_id, $reassigned_var_ids)) {
                    $context->remove($var_id, false);
                }
            }

            $changed_var_ids = array_diff_key(
                array_diff_assoc($jump_context->parent_remove_vars, $parent_remove_vars),
                $reassigned_var_ids,
            );

            foreach ($changed_var_ids as $var_id => $_) {
                $context->removeVarFromConflictingClauses($var_id, is_written: false);

                $type = $context->vars_in_scope[$var_id] ?? null;
                $type_at_jump = $jump_context->vars_in_scope[$var_id] ?? null;

                if ($type !== null && $type_at_jump !== null) {
                    $context->vars_in_scope[$var_id] = Type::combineUnionTypes($type, $type_at_jump, $this->codebase);
                } elseif ($type !== null || ($type_at_jump !== null && ExpressionIdentifier::isPlainVarId($var_id))) {
                    $context->vars_in_scope[$var_id] = ($type ?? $type_at_jump)->setPossiblyUndefined(true);
                }
            }

            $context->vars_possibly_in_scope += $jump_context->vars_possibly_in_scope;
        }

        return $jumps_back;
    }

    /**
     * @param list<PhpParser\Node> $nodes
     */
    private function addUnanalyzedCode(array $nodes, Context $context): void
    {
        foreach ($nodes as $node) {
            $this->unanalyzed_code[spl_object_id($node)] = $node;
        }

        if ($this->variable_use_graph !== null) {
            $this->read_variables ??= ReadVariablesVisitor::collect($this->outermost_statements);
            UnanalyzedCodeReferences::addVariables($this->variable_use_graph, $this->read_variables, $context);
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addStoppingExpr(PhpParser\Node\Expr $expr): void
    {
        $last_expr = end($this->stopping_exprs);

        // it stopped because of an expression in it
        if ($last_expr !== false && self::contains($expr, $last_expr)) {
            return;
        }

        $this->stopping_exprs[] = $expr;
    }

    /**
     * An expression that a `return` or a `throw` takes, and that isn't analysed: nothing runs after it in its scope, so
     * its value doesn't have to be known, and the analysis goes on
     */
    public function addUnanalyzedExit(PhpParser\Node\Expr $expr, Context $context): void
    {
        $this->analysis_stopped = false;
        $this->addUnanalyzedCode([$expr], $context);
        $this->reportUnanalyzedExpr($this->findUnanalyzedExpr($expr), [], $context);
        $this->stopping_exprs = [];
    }

    /**
     * @psalm-mutation-free
     */
    public function hasUnanalyzedCode(): bool
    {
        return $this->unanalyzed_code !== [];
    }

    /**
     * Forgets that the analysis stopped, before statements are analysed again (the next pass of a loop)
     *
     * @psalm-external-mutation-free
     */
    public function resumeAnalysis(): void
    {
        $this->analysis_stopped = false;
        $this->stopping_node = null;
        $this->stopping_exprs = [];
        $this->unanalyzed_expr = null;
        $this->unanalyzed_expr_suppressions = [];
        $this->unanalyzed_code_is_reported = false;
    }

    /**
     * Whether the analysis stops at the node: it does each time a loop analyses it again, even if the code that isn't
     * analysed may have changed the value it stopped for
     *
     * @psalm-external-mutation-free
     */
    public function stopsAt(PhpParser\Node $node, bool $stopped): bool
    {
        if ($stopped) {
            $this->stopping_nodes[spl_object_id($node)] = $node;
        }

        if (!isset($this->stopping_nodes[spl_object_id($node)])) {
            return false;
        }

        $this->stopping_node ??= $node;

        return true;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts the statements after the one the analysis stopped at
     */
    private function skipStatements(array $stmts, Context $context, ?Context $global_context): void
    {
        foreach ($stmts as $stmt) {
            // a function has a scope of its own
            if ($stmt instanceof PhpParser\Node\Stmt\Function_) {
                $this->analyzeStatement($stmt, $context, $global_context);

                continue;
            }

            $conditional_functions = self::getConditionalFunctions($stmt);
            $this->hoistFunctions($conditional_functions);

            foreach ($conditional_functions as $function) {
                $this->analyzeStatement($function, $context, $global_context);
            }

            if (!self::isDeclaration($stmt)) {
                $this->reportUnanalyzedCode($stmt, $context);
            }
        }
    }

    private function reportUnanalyzedCode(?PhpParser\Node\Stmt $stmt, Context $context): void
    {
        if ($stmt === null
            || $this->unanalyzed_code_is_reported
            || $context->collect_initializations
            || $context->has_returned
        ) {
            return;
        }

        $this->unanalyzed_code_is_reported = true;

        $this->addUnanalyzedCodeIssue($stmt, 'scope', self::getDocblockSuppressions($stmt));
    }

    /**
     * @param array<int, string> $suppressed_issues
     */
    private function reportUnanalyzedExpr(
        ?PhpParser\Node\Expr $expr,
        array $suppressed_issues,
        Context $context,
    ): void {
        if ($expr !== null && !$context->collect_initializations) {
            $this->addUnanalyzedCodeIssue($expr, 'statement', $suppressed_issues);
        }
    }

    /**
     * @param 'scope'|'statement' $unanalyzed_part
     * @param array<int, string> $suppressed_issues
     */
    private function addUnanalyzedCodeIssue(
        PhpParser\Node $node,
        string $unanalyzed_part,
        array $suppressed_issues,
    ): void {
        IssueBuffer::maybeAdd(
            new UnanalyzedCode(
                'The code from here to the end of the ' . $unanalyzed_part . ' is not analyzed, as it may depend on a'
                    . ' value that the issue reported before it leaves unknown',
                new CodeLocation($this->source, $node),
            ),
            $this->getSuppressedIssues() + $suppressed_issues,
        );
    }

    /**
     * Skips statements (the body of a function, or members of a class) altogether
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param string|null $message what to report on the first one, if anything
     * @param array<array-key, string> $suppressed_issues
     */
    public function skipAll(array $stmts, Context $context, ?string $message, array $suppressed_issues): void
    {
        $this->outermost_statements = $stmts;

        if ($this->codebase->find_unused_code) {
            UnanalyzedCodeReferences::add($this, $stmts, $context);
        }

        foreach ($stmts as $stmt) {
            if ($message === null || $stmt instanceof PhpParser\Node\Stmt\Nop) {
                continue;
            }

            IssueBuffer::maybeAdd(
                new UnanalyzedCode($message, new CodeLocation($this->source, $stmt, null, true)),
                $suppressed_issues + self::getDocblockSuppressions($stmt),
            );

            return;
        }
    }

    /**
     * The code that isn't analysed may need the suppressions around it
     *
     * @param array<array-key, string> $suppressed_issues by offset in the file
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function markSuppressionsAsUsed(string $file_path, array $suppressed_issues): void
    {
        $used_suppressions = [];

        foreach ($suppressed_issues as $offset => $_) {
            if (is_int($offset)) {
                $used_suppressions[$offset] = true;
            }
        }

        IssueBuffer::addUsedSuppressions([$file_path => $used_suppressions]);
    }

    /**
     * The first expression of a node that the analysis didn't reach, as it stopped before
     */
    private function findUnanalyzedExpr(PhpParser\Node $node): ?PhpParser\Node\Expr
    {
        foreach ($this->stopping_exprs as $stopping_expr) {
            foreach ($this->exprs_stopped_by_plugin as $expr_stopped_by_plugin) {
                if (self::contains($stopping_expr, $expr_stopped_by_plugin)) {
                    continue 2;
                }
            }

            $unanalyzed_expr = $this->findUnanalyzedExprAfter($node, $stopping_expr, $stopping_expr->getEndFilePos());

            if ($unanalyzed_expr !== null) {
                return $unanalyzed_expr;
            }
        }

        return null;
    }

    /**
     * @param bool $is_target whether the node is assigned, not read
     */
    private function findUnanalyzedExprAfter(
        PhpParser\Node $node,
        PhpParser\Node\Expr $stopping_expr,
        int $position,
        bool $is_target = false,
    ): ?PhpParser\Node\Expr {
        foreach ($node->getSubNodeNames() as $name) {
            $is_sub_target = self::isTarget($node, $name, $is_target);
            // what is assigned is analysed before where it goes, except for the keys there (they are analysed first)
            $sub_position = ($node instanceof PhpParser\Node\Expr\Assign
                    || $node instanceof PhpParser\Node\Expr\AssignRef)
                && $name === 'var'
                && self::contains($node->expr, $stopping_expr) ? -1 : $position;

            /** @var mixed $sub_nodes */
            $sub_nodes = $node->{$name};

            foreach (is_array($sub_nodes) ? $sub_nodes : [$sub_nodes] as $sub_node) {
                if (!$sub_node instanceof PhpParser\Node
                    || $sub_node === $stopping_expr
                    || ($sub_node instanceof PhpParser\Node\Stmt
                        && !$sub_node instanceof PhpParser\Node\Stmt\ElseIf_
                        && !$sub_node instanceof PhpParser\Node\Stmt\Case_)
                ) {
                    continue;
                }

                if ($sub_node instanceof PhpParser\Node\Expr && $sub_node->getStartFilePos() > $sub_position) {
                    if ($this->node_data->getType($sub_node) !== null
                        || isset($this->analyzed_exprs_without_type[spl_object_id($sub_node)])
                    ) {
                        continue;
                    }

                    if (!self::needsNoAnalysis($sub_node, $is_sub_target)) {
                        return $sub_node;
                    }
                }

                $unanalyzed_expr = $this->findUnanalyzedExprAfter(
                    $sub_node,
                    $stopping_expr,
                    $sub_position,
                    $is_sub_target,
                );

                if ($unanalyzed_expr !== null) {
                    return $unanalyzed_expr;
                }
            }
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    private static function contains(PhpParser\Node $node, PhpParser\Node $sub_node): bool
    {
        return $node->getStartFilePos() <= $sub_node->getStartFilePos()
            && $node->getEndFilePos() >= $sub_node->getEndFilePos();
    }

    /**
     * Whether a sub node is assigned or unset, not read
     *
     * @psalm-pure
     */
    private static function isTarget(PhpParser\Node $node, string $name, bool $is_target): bool
    {
        return match (true) {
            $node instanceof PhpParser\Node\Expr\Assign,
            $node instanceof PhpParser\Node\Expr\AssignRef,
            $node instanceof PhpParser\Node\StaticVar => $name === 'var',
            $node instanceof PhpParser\Node\Stmt\Foreach_ => $name === 'keyVar' || $name === 'valueVar',
            $node instanceof PhpParser\Node\Stmt\Unset_ => true,
            $node instanceof PhpParser\Node\Expr\List_,
            $node instanceof PhpParser\Node\Expr\Array_ => $is_target,
            $node instanceof PhpParser\Node\ArrayItem => $is_target && $name === 'value',
            $node instanceof PhpParser\Node\Expr\ArrayDimFetch,
            $node instanceof PhpParser\Node\Expr\PropertyFetch => $is_target && $name === 'var',
            default => false,
        };
    }

    /**
     * Whether nothing is lost when an expression isn't analysed, the ones in it aside: a constant value, or a target
     *
     * @psalm-pure
     */
    private static function needsNoAnalysis(PhpParser\Node\Expr $expr, bool $is_target): bool
    {
        return $expr instanceof PhpParser\Node\Scalar
            || $expr instanceof PhpParser\Node\Expr\ConstFetch
            || $expr instanceof PhpParser\Node\Expr\ClassConstFetch
            || $expr instanceof PhpParser\Node\Expr\Array_
            || $expr instanceof PhpParser\Node\Expr\BinaryOp
            || $expr instanceof PhpParser\Node\Expr\UnaryMinus
            || $expr instanceof PhpParser\Node\Expr\UnaryPlus
            || $expr instanceof PhpParser\Node\Expr\BooleanNot
            || $expr instanceof PhpParser\Node\Expr\Cast
            || ($is_target
                && ($expr instanceof PhpParser\Node\Expr\Variable
                    || $expr instanceof PhpParser\Node\Expr\List_
                    || $expr instanceof PhpParser\Node\Expr\ArrayDimFetch
                    || $expr instanceof PhpParser\Node\Expr\PropertyFetch
                    || $expr instanceof PhpParser\Node\Expr\StaticPropertyFetch));
    }

    /**
     * @psalm-pure
     */
    private static function isDeclaration(PhpParser\Node\Stmt $stmt): bool
    {
        return $stmt instanceof PhpParser\Node\Stmt\Nop
            || $stmt instanceof PhpParser\Node\Stmt\Function_
            || $stmt instanceof PhpParser\Node\Stmt\ClassLike
            || $stmt instanceof PhpParser\Node\Stmt\ClassConst
            || $stmt instanceof PhpParser\Node\Stmt\Property;
    }

    /**
     * The first statement of the blocks of a statement that is after a position
     *
     * @psalm-capabilities read-props
     */
    private static function getFirstStatementAfter(PhpParser\Node\Stmt $stmt, int $position): ?PhpParser\Node\Stmt
    {
        foreach (self::getNestedStatements($stmt) as $nested_stmt) {
            if (self::isDeclaration($nested_stmt)) {
                continue;
            }

            $found = $nested_stmt->getStartFilePos() > $position
                ? $nested_stmt
                : self::getFirstStatementAfter($nested_stmt, $position);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @return list<PhpParser\Node\Stmt> the statements of the blocks of a statement
     * @psalm-capabilities read-props
     */
    public static function getNestedStatements(PhpParser\Node\Stmt $stmt): array
    {
        $blocks = match (true) {
            $stmt instanceof PhpParser\Node\Stmt\If_ => [$stmt, ...$stmt->elseifs, $stmt->else],
            $stmt instanceof PhpParser\Node\Stmt\TryCatch => [$stmt, ...$stmt->catches, $stmt->finally],
            $stmt instanceof PhpParser\Node\Stmt\Switch_ => $stmt->cases,
            $stmt instanceof PhpParser\Node\Stmt\For_,
            $stmt instanceof PhpParser\Node\Stmt\Foreach_,
            $stmt instanceof PhpParser\Node\Stmt\While_,
            $stmt instanceof PhpParser\Node\Stmt\Do_,
            $stmt instanceof PhpParser\Node\Stmt\Block,
            $stmt instanceof PhpParser\Node\Stmt\Declare_ => [$stmt],
            default => [],
        };

        $stmts = [];

        foreach ($blocks as $block) {
            foreach ($block->stmts ?? [] as $nested_stmt) {
                $stmts[] = $nested_stmt;
            }
        }

        return $stmts;
    }

    /**
     * @return list<PhpParser\Comment>
     * @psalm-capabilities read-props
     */
    private static function getComments(PhpParser\Node\Stmt $stmt): array
    {
        $comments = $stmt->getComments();

        // a short echo tag has no room for a docblock before it: one before an echoed expression is the echo's
        if ($stmt instanceof PhpParser\Node\Stmt\Echo_) {
            foreach ($stmt->exprs as $echoed_expr) {
                $comments = [...$comments, ...$echoed_expr->getComments()];
            }
        }

        return $comments;
    }

    /**
     * @return array<int, string> the issues the docblocks of a statement suppress, by offset
     */
    public static function getDocblockSuppressions(PhpParser\Node\Stmt $stmt): array
    {
        $suppressed_issues = [];

        foreach (self::getComments($stmt) as $comment) {
            if (!$comment instanceof Doc) {
                continue;
            }

            try {
                $tags = DocComment::parsePreservingLength($comment, true)->tags;
            } catch (DocblockParseException) {
                continue;
            }

            $suppressed_issues = array_replace(
                $suppressed_issues,
                DocblockParser::getSuppressedIssues($tags['psalm-suppress'] ?? []),
            );
        }

        return $suppressed_issues;
    }

    /**
     * @return list<PhpParser\Node\Stmt\Function_> the functions an `if (!function_exists('f'))` declares
     * @psalm-capabilities read-props
     */
    private static function getConditionalFunctions(PhpParser\Node\Stmt $stmt): array
    {
        if (!$stmt instanceof PhpParser\Node\Stmt\If_) {
            return [];
        }

        $functions = [];

        foreach (self::getNestedStatements($stmt) as $nested_stmt) {
            if ($nested_stmt instanceof PhpParser\Node\Stmt\Function_) {
                $functions[] = $nested_stmt;
            }
        }

        return $functions;
    }

    /**
     * Starts dropping the issues raised from here when `$this` is, in code of a trait, of another class using the
     * trait, e.g. after `$this instanceof Invoice` in a trait used by `Order` and by `Invoice`: the code is checked
     * when the trait is analysed for that class. False when they were dropped already or aren't dropped.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    public function startDiscardingIssuesOfAnotherUserOfTheTrait(Context $context): bool
    {
        $this_type = $context->vars_in_scope['$this'] ?? null;

        if ($this_type === null
            || $context->self === null
            || $this->edits_before_another_user_of_the_trait !== null
        ) {
            return false;
        }

        foreach ($this_type->getAtomicTypes() as $this_atomic) {
            if (!$this_atomic instanceof TNamedObject
                || ($this_atomic->extra_types === [] && strtolower($this_atomic->value) === strtolower($context->self))
            ) {
                return false;
            }
        }

        $trait_analyzer = $this->source->getSource();

        if (!$trait_analyzer instanceof TraitAnalyzer
            || !$trait_analyzer->isOfAnotherUser($this->codebase, $this_type, $context->self)
        ) {
            return false;
        }

        $this->edits_before_another_user_of_the_trait = IssueBuffer::startDiscardedRecording();

        return true;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    public function stopDiscardingIssuesOfAnotherUserOfTheTrait(): void
    {
        if ($this->edits_before_another_user_of_the_trait !== null) {
            IssueBuffer::stopDiscardedRecording($this->edits_before_another_user_of_the_trait);
            $this->edits_before_another_user_of_the_trait = null;
        }
    }

    /**
     * @param  array<PhpParser\Node\Stmt>   $stmts
     */
    private function hoistFunctions(array $stmts): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Function_) {
                $function_name = strtolower($stmt->name->name);

                if ($ns = $this->getNamespace()) {
                    $fq_function_name = strtolower($ns) . '\\' . $function_name;
                } else {
                    $fq_function_name = $function_name;
                }

                try {
                    $function_analyzer = new FunctionAnalyzer($stmt, $this->source);

                    if ($function_analyzer->isStorageDeclaration()) {
                        $this->function_analyzers[$fq_function_name] = $function_analyzer;
                    }
                } catch (UnexpectedValueException) {
                    // do nothing
                }
            }
        }
    }

    /**
     * @param  array<PhpParser\Node\Stmt>   $stmts
     */
    private function hoistConstants(
        array $stmts,
        Context $context,
    ): void {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Const_) {
                foreach ($stmt->consts as $const) {
                    ConstFetchAnalyzer::setDeclaredConstType(
                        $this,
                        $const->name->name,
                        SimpleTypeInferer::infer(
                            $this->codebase,
                            $this->node_data,
                            $const->value,
                            $this->getAliases(),
                            $this,
                        ) ?? Type::getMixed(),
                        $context,
                    );
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Expression
                && $stmt->expr instanceof PhpParser\Node\Expr\FuncCall
                && $stmt->expr->name instanceof PhpParser\Node\Name
                && $stmt->expr->name->getParts() === ['define']
                && !$stmt->expr->isPartialFunctionApplication()
                && isset(($define_args = $stmt->expr->getArgs())[1])
            ) {
                $const_name = ConstFetchAnalyzer::getConstName(
                    $define_args[0]->value,
                    $this->node_data,
                    $this->codebase,
                    $this->getAliases(),
                );

                if ($const_name !== null) {
                    ConstFetchAnalyzer::setConstType(
                        $this,
                        $const_name,
                        SimpleTypeInferer::infer(
                            $this->codebase,
                            $this->node_data,
                            $define_args[1]->value,
                            $this->getAliases(),
                            $this,
                        ) ?? Type::getMixed(),
                        $context,
                    );
                }
            }
        }
    }

    /**
     * The type of a static property a trace names (`self::$items`, `Foo::$items`): what the context knows of it, or
     * its declared type
     */
    private function getStaticPropertyTraceType(
        Context $context,
        string $traced_variable,
    ): ?Union {
        if (preg_match('/^([\\w\\\\]+)::\\$(\\w+)$/D', $traced_variable, $matches) !== 1) {
            return null;
        }

        [, $class_name, $property_name] = $matches;
        $fq_class_name = match (strtolower($class_name)) {
            'self', 'static' => $context->self,
            'parent' => $this->getParentFQCLN(),
            default => Type::getFQCLNFromString($class_name, $this->getAliases()),
        };

        if ($fq_class_name === null || !$this->codebase->classOrInterfaceOrEnumExists($fq_class_name)) {
            return null;
        }

        $property_id = $fq_class_name . '::$' . $property_name;

        // `static::$x` is kept under its own key, which the caller has already looked up
        if (strtolower($class_name) !== 'static' && isset($context->vars_in_scope[$property_id])) {
            return $context->vars_in_scope[$property_id];
        }

        $declaring_class = $this->codebase->properties->getDeclaringClassForProperty(
            $property_id,
            true,
            $this,
        );

        if ($declaring_class === null) {
            return null;
        }

        $class_storage = $this->codebase->classlike_storage_provider->get($declaring_class);
        $property = $class_storage->properties[$property_name];

        if (!$property->is_static) {
            return null;
        }

        return $property->type
            ? TypeExpander::expandUnion(
                $this->codebase,
                $property->type,
                $class_storage->name,
                $class_storage->name,
                $class_storage->parent_class,
            )
            : Type::getMixed();
    }

    /**
     * @param list<array{string, bool}> $checked_types
     */
    private function analyzeCheckedTypes(
        PhpParser\Node\Stmt $stmt,
        Context $context,
        array $checked_types,
    ): void {
        foreach ($checked_types as [$check_type_line, $is_exact]) {
            [$checked_var, $check_type_string] = array_map(
                trim(...),
                explode('=', self::joinDocblockLines($check_type_line), 2),
            ) + ['', ''];

            if ($check_type_string === '' || $checked_var === '') {
                IssueBuffer::maybeAdd(
                    new InvalidDocblock(
                        "Invalid format for @psalm-check-type" . ($is_exact ? "-exact" : ""),
                        new CodeLocation($this->source, $stmt),
                    ),
                    $this->getSuppressedIssues(),
                );
            } else {
                $checked_var_id = $checked_var;
                $possibly_undefined = strrpos($checked_var_id, "?") === strlen($checked_var_id) - 1;
                if ($possibly_undefined) {
                    $checked_var_id = substr($checked_var_id, 0, strlen($checked_var_id) - 1);
                }

                if (!isset($context->vars_in_scope[$checked_var_id])) {
                    IssueBuffer::maybeAdd(
                        new InvalidDocblock(
                            "Attempt to check undefined variable $checked_var_id",
                            new CodeLocation($this->source, $stmt),
                        ),
                        $this->getSuppressedIssues(),
                    );
                } else {
                    try {
                        $checked_type = $context->vars_in_scope[$checked_var_id];

                        // a type variable is contained by any type, which records no bound here: check what it holds
                        $type_variable_resolver = new TypeVariableResolver(
                            $this->codebase,
                            construction_site_only: false,
                        );
                        $type_variable_resolver->traverse($checked_type);

                        $type_aliases = $this->getTypeAliases();

                        $check_tokens = TypeTokenizer::getFullyQualifiedTokens(
                            $check_type_string,
                            $this->getAliases(),
                            $this->getTemplateTypeMap(),
                            $type_aliases,
                        );
                        $check_type = TypeParser::parseTokens(
                            $check_tokens,
                            null,
                            $this->getTemplateTypeMap() ?? [],
                            $type_aliases,
                            true,
                        );

                        /** @psalm-suppress InaccessibleProperty We just created this type */
                        $check_type->possibly_undefined = $possibly_undefined;

                        if ($check_type->possibly_undefined !== $checked_type->possibly_undefined
                            || !UnionTypeComparator::isContainedBy(
                                $this->codebase,
                                $checked_type,
                                $check_type,
                                allow_float_int_equality: !$is_exact,
                            )
                            || ($is_exact && !UnionTypeComparator::isContainedBy(
                                $this->codebase,
                                $check_type,
                                $checked_type,
                                allow_float_int_equality: false,
                            ))
                        ) {
                            $check_var = $checked_var_id . ($checked_type->possibly_undefined ? "?" : "");
                            IssueBuffer::maybeAdd(
                                new CheckType(
                                    "Checked variable $checked_var = {$check_type->getId()} does not match "
                                        . "$check_var = {$checked_type->getId()}",
                                    new CodeLocation($this->source, $stmt),
                                ),
                                $this->getSuppressedIssues(),
                            );
                        }
                    } catch (TypeParseTreeException $e) {
                        IssueBuffer::maybeAdd(
                            new InvalidDocblock(
                                $e->getMessage(),
                                new CodeLocation($this->source, $stmt),
                            ),
                            $this->getSuppressedIssues(),
                        );
                    }
                }
            }
        }
    }

    /**
     * A tag over several docblock lines carries the ` * ` of each line.
     *
     * @psalm-pure
     */
    private static function joinDocblockLines(string $tag_text): string
    {
        return (string) preg_replace('/\s*\n\s*\*?\s*/', ' ', $tag_text);
    }

    /**
     * A class, enum or interface declared inside another statement, e.g. in a condition
     */
    private function analyzeNestedClassLike(
        PhpParser\Node\Stmt\ClassLike $stmt,
        Context $context,
        ?Context $global_context,
    ): void {
        // the storage is keyed by the name in the namespace the class is declared in
        $fq_class_name = $stmt->name !== null
            ? Type::getFQCLNFromString($stmt->name->name, $this->getAliases())
            : null;

        try {
            if ($stmt instanceof PhpParser\Node\Stmt\Interface_ && $fq_class_name !== null) {
                (new InterfaceAnalyzer($stmt, $this->source, $fq_class_name))->analyze($global_context);
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Class_ || $stmt instanceof PhpParser\Node\Stmt\Enum_) {
                $class_analyzer = new ClassAnalyzer(
                    $stmt,
                    $this->source,
                    $fq_class_name,
                );

                $class_analyzer->analyze(
                    null,
                    $global_context,
                    // the class is analysed without the context of the code declaring it, which is only known here
                    $stmt->name === null && CliOutput::isInCliOnlyCode($this, $context),
                );
            }
        } catch (InvalidArgumentException) {
            // disregard this exception, we'll likely see it elsewhere in the form
            // of an issue
        }
    }

    /**
     * The statements that declare something, mark a position or are not understood
     *
     * @return false|null
     */
    private function analyzeDeclarationStatement(
        PhpParser\Node\Stmt $stmt,
        Context $context,
        ?Context $global_context,
    ): ?bool {
        if ($stmt instanceof PhpParser\Node\Stmt\Trait_) {
            TraitAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\ClassLike) {
            $this->analyzeNestedClassLike($stmt, $context, $global_context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Nop) {
            // do nothing
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Goto_) {
            /** @var int|null $label_offset */
            $label_offset = $stmt->getAttribute(ScopeAnalyzer::LABEL_OFFSET_ATTRIBUTE);

            if ($label_offset !== null) {
                $this->jumps_back[$stmt->getStartFilePos()] = [$label_offset, clone $context];
            }
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Label) {
            // a goto anywhere in the function may go to it
            if ($context->collect_initializations) {
                $context->has_returned = false;
            }
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Declare_) {
            DeclareAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\HaltCompiler) {
            $context->has_returned = true;
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Block) {
            return $this->analyze($stmt->stmts, $context, $global_context);
        } elseif (IssueBuffer::accepts(
            new UnrecognizedStatement(
                'Psalm does not understand ' . $stmt::class,
                new CodeLocation($this->source, $stmt),
            ),
            $this->getSuppressedIssues(),
        )) {
            return false;
        }

        return null;
    }

    /**
     * @return false|null
     */
    private function analyzeStatement(
        PhpParser\Node\Stmt $stmt,
        Context $context,
        ?Context $global_context,
    ): ?bool {
        // it never runs, and its name is the one of another class-like
        if ($stmt instanceof PhpParser\Node\Stmt\ClassLike
            && $stmt->name !== null
            && $this->codebase->classlikes->isReplacedByAlias(
                Type::getFQCLNFromString($stmt->name->name, $this->getAliases()),
            )
        ) {
            return null;
        }

        if ($this->codebase->config->eventDispatcher->before_statement_checks !== []
            && $this->dispatchBeforeStatementAnalysis($stmt, $context) === false
        ) {
            // the plugin knows it
            $this->unanalyzed_code_is_reported = true;

            return false;
        }

        if ($this->file_analyzer->project_analyzer->debug_lines) {
            fwrite(STDERR, $this->getFilePath() . ':' . $stmt->getLine() . "\n");
        }

        // the clauses an earlier statement's expression reconciled are established after it like the others
        $context->reconciled_expression_clauses = [];

        $ignored_variable_property = $context->ignore_variable_property;
        $ignored_variable_method = $context->ignore_variable_method;
        $new_issues = [];
        $traced_variables = [];
        $checked_types = [];
        $this->parsed_docblock = null;
        $this->parsed_doc_comment = null;

        foreach (self::getComments($stmt) as $docblock) {
            if (!$docblock instanceof Doc) {
                continue;
            }

            $this->parseStatementDocblock($docblock, $stmt);
            $tags = $this->parsed_docblock->tags ?? [];

            foreach ($tags['psalm-trace'] ?? [] as $traced_variable_line) {
                $names = preg_split('/[\s,]+/', $traced_variable_line, -1, PREG_SPLIT_NO_EMPTY);

                if ($names !== false) {
                    $traced_variables = [...$traced_variables, ...$names];
                }
            }

            foreach ($tags['psalm-check-type'] ?? [] as $inexact_check) {
                $checked_types[] = [$inexact_check, false];
            }
            foreach ($tags['psalm-check-type-exact'] ?? [] as $exact_check) {
                $checked_types[] = [$exact_check, true];
            }

            if (isset($tags['psalm-ignore-variable-method'])) {
                $context->ignore_variable_method = true;
            }

            if (isset($tags['psalm-ignore-variable-property'])) {
                $context->ignore_variable_property = true;
            }

            if (isset($tags['psalm-suppress'])) {
                // the suppressions of every docblock of the statement are removed after it
                $new_issues += ExpressionAnalyzer::addSuppressions($this, $tags['psalm-suppress'], $stmt);
            }

            $this->analyzeScopeThis($stmt, $context);

            if (isset($this->parsed_docblock->combined_tags['var'])
                && !($stmt instanceof PhpParser\Node\Stmt\Expression
                    && $stmt->expr instanceof PhpParser\Node\Expr\Assign)
                && !$stmt instanceof PhpParser\Node\Stmt\Foreach_
                && !$stmt instanceof PhpParser\Node\Stmt\Return_
                && !$stmt instanceof PhpParser\Node\Stmt\Property
                && !(($stmt instanceof PhpParser\Node\Stmt\Global_ || $stmt instanceof PhpParser\Node\Stmt\Static_)
                    && $docblock === $stmt->getDocComment())
            ) {
                $var_comments = CommentAnalyzer::getVarComments($docblock, $this, $stmt);

                if ($stmt instanceof PhpParser\Node\Stmt\ClassConst) {
                    // only the last type counts
                    $var_comments = array_slice($var_comments, -1);
                }

                foreach ($var_comments as $var_comment) {
                    AssignmentAnalyzer::assignTypeFromVarDocblock($this, $stmt, $var_comment, $context);
                }
            }
        }

        $is_unevaluated = $context->has_returned
            && !$context->collect_initializations
            && !self::isDeclaration($stmt)
            && !$stmt instanceof PhpParser\Node\Stmt\HaltCompiler
            && !$stmt instanceof PhpParser\Node\Stmt\Declare_;
        $analysis_result = null;

        if (!$is_unevaluated) {
            $enclosing_statement_start = $this->statement_start;
            $this->statement_start = (int) $stmt->getAttribute('startFilePos');
            $analysis_result = $this->analyzeStatementOfItsKind($stmt, $context, $global_context);
            $this->statement_start = $enclosing_statement_start;
        } elseif ($this->codebase->reportsUselessCode()) {
            IssueBuffer::maybeAdd(
                new UnevaluatedCode(
                    'Expressions after return/throw/continue',
                    new CodeLocation($this->source, $stmt),
                ),
                $this->getSuppressedIssues(),
            );
        }

        if ($new_issues !== []) {
            $this->removeSuppressedIssues($new_issues);
        }

        $context->ignore_variable_property = $ignored_variable_property;
        $context->ignore_variable_method = $ignored_variable_method;

        if ($is_unevaluated) {
            return null;
        }

        if ($analysis_result === false || $this->analysis_stopped) {
            return false;
        }

        foreach ($traced_variables as $traced_variable) {
            $traced_type = $context->vars_in_scope[$traced_variable]
                ?? $this->getStaticPropertyTraceType($context, $traced_variable);

            if ($traced_type !== null) {
                IssueBuffer::maybeAdd(
                    new Trace(
                        $traced_variable . ': ' . $traced_type->getId(),
                        new CodeLocation($this->source, $stmt),
                    ),
                    $this->getSuppressedIssues(),
                );
            } else {
                IssueBuffer::maybeAdd(
                    new UndefinedTrace(
                        'Attempt to trace undefined variable ' . $traced_variable,
                        new CodeLocation($this->source, $stmt),
                    ),
                    $this->getSuppressedIssues(),
                );
            }
        }

        $this->analyzeCheckedTypes($stmt, $context, $checked_types);

        return null;
    }

    /**
     * @return false|null
     */
    private function analyzeStatementOfItsKind(
        PhpParser\Node\Stmt $stmt,
        Context $context,
        ?Context $global_context,
    ): ?bool {
        TryAnalyzer::addThrownTypesToFinally($this, $stmt, $context);
        $result = null;
        // copied only where it is needed: writing to an array that has a copy duplicates it
        $parent_remove_vars = $this->has_jumps_back ? $context->parent_remove_vars : null;

        if ($stmt instanceof PhpParser\Node\Stmt\If_) {
            $result = IfElseAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\TryCatch) {
            $result = TryAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\For_) {
            $result = ForAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Foreach_) {
            $result = ForeachAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\While_) {
            WhileAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Do_) {
            DoAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Const_) {
            ConstFetchAnalyzer::analyzeConstAssignment($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Unset_) {
            UnsetAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Return_) {
            ReturnAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Switch_) {
            $result = SwitchAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Break_) {
            BreakAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Continue_) {
            ContinueAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Static_) {
            StaticAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Echo_) {
            EchoAnalyzer::analyze($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Function_) {
            FunctionAnalyzer::analyzeStatement($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Expression) {
            $result = ExpressionAnalyzer::analyze($this, $stmt->expr, $context, false, $stmt);

            if ($result !== false) {
                UnusedExpressionAnalyzer::analyze($this, $stmt, $context);
            }

            if ($result !== false && $stmt->expr instanceof PhpParser\Node\Expr\New_) {
                $new_type = $this->node_data->getType($stmt->expr);

                if ($new_type !== null) {
                    // nothing holds the new object: it dies right away
                    DestructorAnalyzer::chargeDestruction(
                        $this,
                        $context,
                        $new_type,
                        'the discarded new object',
                        $stmt->expr,
                    );
                }
            }
        } elseif ($stmt instanceof PhpParser\Node\Stmt\InlineHTML) {
            // do nothing
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Global_) {
            GlobalAnalyzer::analyze($this, $stmt, $context, $global_context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Property) {
            InstancePropertyAssignmentAnalyzer::analyzeStatement($this, $stmt, $context);
        } elseif ($stmt instanceof PhpParser\Node\Stmt\ClassConst) {
            ClassConstAnalyzer::analyzeAssignment($this, $stmt, $context);
        } else {
            $result = $this->analyzeDeclarationStatement($stmt, $context, $global_context);
        }

        if ($result === false) {
            return false;
        }

        $is_loop = $stmt instanceof PhpParser\Node\Stmt\For_
            || $stmt instanceof PhpParser\Node\Stmt\Foreach_
            || $stmt instanceof PhpParser\Node\Stmt\While_
            || $stmt instanceof PhpParser\Node\Stmt\Do_;

        if ($parent_remove_vars !== null
            && ($is_loop || $stmt instanceof PhpParser\Node\Stmt\If_ || $stmt instanceof PhpParser\Node\Stmt\Switch_)
            && $this->addVarsOfJumpsBack($stmt, $context, $parent_remove_vars)
        ) {
            // the code after it may have a label that another goto goes to
            $context->has_returned = false;
        }

        if ($is_loop) {
            TryAnalyzer::addThrownTypesToFinally($this, $stmt, $context, true);
        }

        return $this->afterStatementAnalysis($stmt, $context);
    }

    /**
     * Once a statement is analyzed, the variables bound to static variables or globals write them (see
     * StaticAnalyzer::taintBoundStaticVariables() and GlobalAnalyzer::taintBoundGlobals()), and plugins are told
     */
    private function afterStatementAnalysis(
        PhpParser\Node\Stmt $stmt,
        Context $context,
    ): ?false {
        StaticAnalyzer::taintBoundStaticVariables($this, $context);
        GlobalAnalyzer::taintBoundGlobals($this, $context);

        if ($this->codebase->config->eventDispatcher->after_statement_checks === []) {
            return null;
        }

        if ($this->dispatchAfterStatementAnalysis($stmt, $context) === false) {
            // the plugin knows it
            $this->unanalyzed_code_is_reported = true;

            return false;
        }

        return null;
    }

    private function dispatchAfterStatementAnalysis(
        PhpParser\Node\Stmt $stmt,
        Context $context,
    ): ?false {
        $event = new AfterStatementAnalysisEvent(
            $stmt,
            $context,
            $this,
            $this->codebase,
            [],
        );

        $result = $this->codebase->config->eventDispatcher->dispatchAfterStatementAnalysis($event);
        FileManipulationBuffer::add($this->getFilePath(), $event->getFileReplacements());

        return $result;
    }

    private function dispatchBeforeStatementAnalysis(
        PhpParser\Node\Stmt $stmt,
        Context $context,
    ): ?false {
        $event = new BeforeStatementAnalysisEvent(
            $stmt,
            $context,
            $this,
            $this->codebase,
            [],
        );

        $result = $this->codebase->config->eventDispatcher->dispatchBeforeStatementAnalysis($event);
        FileManipulationBuffer::add($this->getFilePath(), $event->getFileReplacements());

        return $result;
    }

    private function parseStatementDocblock(
        PhpParser\Comment\Doc $docblock,
        PhpParser\Node\Stmt $stmt,
    ): void {
        $this->parsed_doc_comment = $docblock;

        try {
            $this->parsed_docblock = DocComment::parsePreservingLength($docblock);
        } catch (DocblockParseException $e) {
            IssueBuffer::maybeAdd(
                new InvalidDocblock(
                    $e->getMessage(),
                    new CodeLocation($this->getSource(), $stmt, null, true),
                ),
                $this->getSuppressedIssues(),
            );

            $this->parsed_docblock = DocComment::parsePreservingLength($docblock, true);
        }
    }

    private function analyzeScopeThis(PhpParser\Node\Stmt $stmt, Context $context): void
    {
        $comments = $this->parsed_docblock;

        if (isset($comments->tags['psalm-scope-this'])) {
            assert(count($comments->tags['psalm-scope-this']));
            $trimmed = trim(reset($comments->tags['psalm-scope-this']));
            $scope_fqcn = Type::getFQCLNFromString($trimmed, $this->getAliases());

            if (!$this->getCodebase()->classExists($scope_fqcn, null, $context)) {
                IssueBuffer::maybeAdd(
                    new UndefinedDocblockClass(
                        'Scope class ' . $scope_fqcn . ' does not exist',
                        new CodeLocation($this->getSource(), $stmt, null, true),
                        $scope_fqcn,
                    ),
                    $this->getSuppressedIssues(),
                );
            } else {
                $this_type = Type::parseString($scope_fqcn);
                $context->self = $scope_fqcn;
                $context->vars_in_scope['$this'] = $this_type;
                $this->setFQCLN($scope_fqcn);
            }
        }
    }

    /**
     * @param  array<PhpParser\Node\Stmt>   $stmts
     */
    private function checkUnreferencedVars(array $stmts, Context $context): void
    {
        $source = $this->getSource();
        $codebase = $source->getCodebase();
        $function_storage = $source instanceof FunctionLikeAnalyzer ? $source->getFunctionLikeStorage($this) : null;

        $project_analyzer = $this->getProjectAnalyzer();

        if ($this->variable_use_graph
            && $codebase->config->limit_method_complexity
            && $source instanceof FunctionLikeAnalyzer
            && !$source instanceof ClosureAnalyzer
            && $function_storage
            && $function_storage->location
        ) {
            [$count, , $unique_destinations, $mean] = $this->variable_use_graph->getEdgeStats();

            $average_destination_branches_converging = $unique_destinations > 0 ? $count / $unique_destinations : 0;

            if ($count > $codebase->config->max_graph_size
                && $mean > $codebase->config->max_avg_path_length
                && $average_destination_branches_converging > 1.1
            ) {
                $graph_stats = ' (method graph size = ' . $count .', average path length = ' . round($mean) . ')';

                IssueBuffer::maybeAdd(
                    $source instanceof FunctionAnalyzer
                        ? new ComplexFunction(
                            'This function’s complexity is greater than the project limit' . $graph_stats,
                            $function_storage->location,
                        )
                        : new ComplexMethod(
                            'This method’s complexity is greater than the project limit' . $graph_stats,
                            $function_storage->location,
                        ),
                    $this->getSuppressedIssues(),
                );
            }
        }

        foreach ($this->unused_var_locations as [$var_id, $original_location, $suppressed_issues]) {
            if (str_starts_with($var_id, '$_')) {
                continue;
            }

            if ($function_storage) {
                $param_index = $function_storage->getParamOffset(substr($var_id, 1));
                if ($param_index !== null) {
                    $param = $function_storage->params[$param_index];

                    if ($param->location
                        && ($original_location->raw_file_end === $param->location->raw_file_end
                            || $param->by_ref)
                    ) {
                        continue;
                    }
                }
            }

            $assignment_node = DataFlowNode::getForAssignment($var_id, $original_location);

            if ($this->variable_use_graph
                && !$this->isReadOutsideOfItsScope($var_id, $context)
                && !$this->variable_use_graph->isVariableUsed($assignment_node)
            ) {
                if (isset($this->foreach_var_positions[$var_id][$original_location->raw_file_start])) {
                    $issue = new UnusedForeachValue(
                        $var_id . ' is never referenced or the value is not used',
                        $original_location,
                    );
                } else {
                    if ($this->hasImpureDestructor($context->vars_in_scope[$var_id] ?? null, $codebase)) {
                        continue;
                    }
                    $issue = new UnusedVariable(
                        $var_id . ' is never referenced or the value is not used',
                        $original_location,
                    );
                }

                // removing a value that is stored into an array element would leave the store without it
                if ($codebase->alter_code
                    && $issue instanceof UnusedVariable
                    && !$this->variable_use_graph->isStoredIntoArrayElement($assignment_node)
                    && isset($project_analyzer->getIssuesToFix()['UnusedVariable'])
                    && !IssueBuffer::isSuppressed($issue, $suppressed_issues)
                ) {
                    UnusedAssignmentRemover::removeAssignment(
                        $this->getCodebase(),
                        $stmts,
                        $original_location,
                        fn(PhpParser\Node\Expr\Variable $var): bool => $this->isUsedWrite($var, $context),
                    );
                }

                IssueBuffer::maybeAdd(
                    $issue,
                    $suppressed_issues,
                    $issue instanceof UnusedVariable,
                );
            }
        }
    }

    /**
     * Whether the value a write gives the variable is read afterwards, as for an assignment checked above, or stored
     * into an array element, which would be left without it
     */
    private function isUsedWrite(PhpParser\Node\Expr\Variable $var, Context $context): bool
    {
        if (!is_string($var->name) || !$this->variable_use_graph) {
            return true;
        }

        $var_id = '$' . $var->name;
        $assignment_node = DataFlowNode::getForAssignment($var_id, new CodeLocation($this->getSource(), $var));

        return $this->isReadOutsideOfItsScope($var_id, $context)
            || $this->variable_use_graph->isVariableUsed($assignment_node)
            || $this->variable_use_graph->isStoredIntoArrayElement($assignment_node);
    }

    /**
     * Whether code that the data flow of these statements doesn't follow may read the variable: that of a reference to
     * it, or of a function-like of the file that takes the global (`global $x`, `$GLOBALS['x']`)
     */
    private function isReadOutsideOfItsScope(string $var_id, Context $context): bool
    {
        if (isset($this->byref_uses[$var_id])
            || isset($context->referenced_globals[$var_id])
            || VariableFetchAnalyzer::isSuperGlobal($var_id)
        ) {
            return true;
        }

        if (!$context->is_global) {
            return false;
        }

        $file_storage = $this->codebase->file_storage_provider->get($this->file_path);

        return $file_storage->has_dynamic_global
            || isset($file_storage->global_variables[substr($var_id, 1)]);
    }

    /**
     * @psalm-mutation-free
     */
    private function hasImpureDestructor(?Union $type, Codebase $codebase): bool
    {
        if ($type === null) {
            return false;
        }

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject) {
                continue;
            }

            $destructor_id = DestructorAnalyzer::getDestructorId($codebase, $atomic_type->value);

            if ($destructor_id === null) {
                continue;
            }

            $destructor = $codebase->methods->getStorage($destructor_id);

            if ($destructor->has_mutations_annotation && $destructor->capabilities === Capabilities::ALL) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasVariable(string $var_name): bool
    {
        return isset($this->all_vars[$var_name]);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function registerVariable(string $var_id, CodeLocation $location, ?int $branch_point): void
    {
        $this->all_vars[$var_id] = $location;

        if ($branch_point) {
            $this->var_branch_points[$var_id] = $branch_point;
        }

        $this->registerVariableAssignment($var_id, $location);
    }

    /**
     * A variable of the enclosing scope these statements read without assigning it
     *
     * @psalm-external-mutation-free
     */
    public function registerEnclosingVariable(string $var_id, CodeLocation $location): void
    {
        $this->all_vars[$var_id] = $location;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function registerVariableAssignment(string $var_id, CodeLocation $location): void
    {
        if (!$this->tracksVariableAssignments()) {
            return;
        }

        $this->unused_var_locations[$location->getHash()] = [$var_id, $location, $this->getSuppressedIssues()];
    }

    /**
     * Whether the assignments registerVariableAssignment() records are read: by the unused variable checks, or to
     * link the assignments of a possibly undefined variable in the data flow graph
     *
     * @psalm-mutation-free
     */
    public function tracksVariableAssignments(): bool
    {
        return $this->data_flow_graph !== null || $this->codebase->find_unused_variables;
    }

    /**
     * @return array<string, array{string, CodeLocation, array<array-key, string>}>
     */
    public function getUnusedVarLocations(): array
    {
        return $this->unused_var_locations;
    }

    public function registerPossiblyUndefinedVariable(
        string $undefined_var_id,
        PhpParser\Node\Expr\Variable $stmt,
    ): void {
        if (!$this->data_flow_graph) {
            return;
        }

        $use_location = new CodeLocation($this->getSource(), $stmt);
        $use_node = DataFlowNode::getForAssignment($undefined_var_id, $use_location);

        $stmt_type = $this->node_data->getType($stmt);

        if ($stmt_type) {
            $stmt_type = $stmt_type->addParentNodes([$use_node->id => $use_node]);
            $this->node_data->setType($stmt, $stmt_type);
        }

        foreach ($this->unused_var_locations as [$var_id, $original_location]) {
            if ($var_id === $undefined_var_id) {
                $parent_node = DataFlowNode::getForAssignment($var_id, $original_location);

                $this->data_flow_graph->addPath($parent_node, $use_node, '=');
            }
        }
    }

    /**
     * @param array{int, int}|null $code_range only the assignments between these file offsets
     * @return array<string, DataFlowNode>
     * @psalm-mutation-free
     */
    public function getParentNodesForPossiblyUndefinedVariable(
        string $undefined_var_id,
        ?array $code_range = null,
    ): array {
        if (!$this->data_flow_graph) {
            return [];
        }

        $parent_nodes = [];

        foreach ($this->unused_var_locations as [$var_id, $original_location]) {
            if ($var_id === $undefined_var_id
                && ($code_range === null
                    || ($original_location->raw_file_start >= $code_range[0]
                        && $original_location->raw_file_end <= $code_range[1]))
            ) {
                $assignment_node = DataFlowNode::getForAssignment($var_id, $original_location);
                $parent_nodes[$assignment_node->id] = $assignment_node;
            }
        }

        return $parent_nodes;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function markCapturedByReference(string $var_id, bool $read): void
    {
        $this->vars_captured_by_reference[$var_id] = $read || ($this->vars_captured_by_reference[$var_id] ?? false);
    }

    /**
     * @psalm-mutation-free
     */
    public function isCapturedByReference(string $var_id): bool
    {
        return isset($this->vars_captured_by_reference[$var_id]);
    }

    /**
     * @psalm-mutation-free
     */
    public function isReadThroughReference(string $var_id): bool
    {
        return $this->vars_captured_by_reference[$var_id] ?? false;
    }

    /**
     * The first appearance of the variable in this set of statements being evaluated
     *
     * @psalm-mutation-free
     */
    public function getFirstAppearance(string $var_id): ?CodeLocation
    {
        return $this->all_vars[$var_id] ?? null;
    }

    /**
     * @psalm-mutation-free
     */
    public function getBranchPoint(string $var_id): ?int
    {
        return $this->var_branch_points[$var_id] ?? null;
    }

    /**
     * The offsets of the assignments whose value the variable may hold
     *
     * @return list<int>
     * @psalm-mutation-free
     */
    public static function getAssignmentOffsets(Context $context, string $var_id): array
    {
        if (!isset($context->assigned_var_ids[$var_id])) {
            return [];
        }

        [$assignment_after_branches, $offsets] = $context->branch_assigned_var_offsets[$var_id] ?? [null, []];

        return $assignment_after_branches === $context->assigned_var_ids[$var_id]
            ? $offsets
            : [$context->assigned_var_ids[$var_id]];
    }

    /**
     * The offsets of the assignments whose value each mixed variable assigned in the function may hold
     *
     * @return array<string, list<int>>
     * @psalm-mutation-free
     */
    public static function getMixedAssignmentOffsets(Context $context): array
    {
        $offsets = [];

        foreach ($context->assigned_var_ids as $var_id => $_) {
            if (isset($context->vars_in_scope[$var_id]) && $context->vars_in_scope[$var_id]->hasMixed()) {
                $offsets[$var_id] = self::getAssignmentOffsets($context, $var_id);
            }
        }

        return $offsets;
    }

    /**
     * The mixed variable is typed from here on: the assignments whose value it holds are not reported. One made before
     * the statements being analysed may reach the code after them another way: it is only not reported if it does not
     * leave the variable mixed after the statement around them
     *
     * @param bool $enclosing_loops see IssueBuffer::remove()
     */
    public function removeMixedAssignments(Context $context, string $var_id, bool $enclosing_loops = true): void
    {
        if ($this->node_data->keepsMixedAssignments()) {
            return;
        }

        $first_appearance = $this->getFirstAppearance($var_id);

        if (!$first_appearance) {
            return;
        }

        foreach (self::getAssignmentOffsets($context, $var_id) ?: [$first_appearance->raw_file_start] as $offset) {
            if ($offset >= $this->block_start) {
                $this->removeMixedAssignment($context, $offset, $enclosing_loops);
            } else {
                $this->outer_mixed_assignments[$offset] = [$var_id, $enclosing_loops];
            }
        }
    }

    private function removeOuterMixedAssignments(Context $context): void
    {
        foreach ($this->outer_mixed_assignments as $offset => [$var_id, $enclosing_loops]) {
            if ($offset < $this->block_start) {
                continue;
            }

            unset($this->outer_mixed_assignments[$offset]);

            // still reported if it is one of the assignments leaving the variable mixed after the statement
            if ($context->has_returned
                || !isset($context->vars_in_scope[$var_id])
                || !$context->vars_in_scope[$var_id]->hasMixed()
                || !in_array($offset, self::getAssignmentOffsets($context, $var_id), true)
            ) {
                $this->removeMixedAssignment($context, $offset, $enclosing_loops);
            }
        }
    }

    private function removeMixedAssignment(Context $context, int $offset, bool $enclosing_loops): void
    {
        if ($this->shouldCountMixed($context)) {
            $this->codebase->analyzer->decrementMixedCount($this->getFilePath());
        }

        IssueBuffer::remove($this->getFilePath(), 'MixedAssignment', $offset, $enclosing_loops);
    }

    /**
     * Whether the mixed and non-mixed counts (the inferred-type percentage) include
     * the expressions analysed here (see $counts_mixed)
     *
     * @psalm-mutation-free
     */
    public function shouldCountMixed(Context $context): bool
    {
        return $this->counts_mixed && !$context->collect_initializations;
    }

    public function countMixed(Context $context, bool $is_mixed): void
    {
        if (!$this->shouldCountMixed($context)) {
            return;
        }

        if ($is_mixed) {
            $this->codebase->analyzer->incrementMixedCount($this->getFilePath());
        } else {
            $this->codebase->analyzer->incrementNonMixedCount($this->getFilePath());
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs|read-globals|write-globals
     */
    public function addVariableInitialization(string $var_id, int $branch_point): void
    {
        $file_contents = $this->codebase->getFileContents($this->getFilePath());
        // the text before `<?=` is not PHP code
        if (substr($file_contents, $branch_point, 3) === '<?=') {
            return;
        }

        $newline_pos = (int)strrpos($file_contents, "\n", $branch_point - strlen($file_contents)) + 1;
        // the statement may follow other code on its line
        $indentation_length = strspn($file_contents, " \t", $newline_pos, $branch_point - $newline_pos);
        $indentation = substr($file_contents, $newline_pos, $indentation_length);

        FileManipulationBuffer::add($this->getFilePath(), [
            new FileManipulation($branch_point, $branch_point, $var_id . ' = null;' . "\n" . $indentation),
        ]);
    }

    #[Override]
    public function getFileAnalyzer(): FileAnalyzer
    {
        return $this->file_analyzer;
    }

    #[Override]
    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }

    /**
     * Whether this analysis takes part with every other analysis of its code in deciding on a change to it: a trait
     * is analysed for each class using it, and an analysis of part of the project may leave some of them out
     */
    public function isEveryAnalysisOfItsCode(): bool
    {
        return !$this->codebase->analyzer->analyzes_part_of_the_project || !$this->isInTrait();
    }

    /**
     * Whether the code is in a trait, which is analysed for each class using it, possibly in another process
     */
    public function isInTrait(): bool
    {
        return $this->getClassLikeAnalyzer() instanceof TraitAnalyzer;
    }

    /**
     * The analyzer of the class-like the code is in, through the closures and functions around it
     */
    public function getClassLikeAnalyzer(): ?ClassLikeAnalyzer
    {
        $source = $this->source;

        while (!$source instanceof ClassLikeAnalyzer && !$source instanceof FileAnalyzer) {
            $source = $source->getSource();
        }

        return $source instanceof ClassLikeAnalyzer ? $source : null;
    }

    /**
     * @return array<PhpParser\Node\Stmt>
     * @psalm-mutation-free
     */
    public function getOutermostStatements(): array
    {
        return $this->outermost_statements;
    }

    /**
     * Records that the exception of a class thrown at a location is a value of the given template (`throw $e` of type
     * `E`, or a call throwing a template of its callee that is bound to `E`): another class thrown at the same
     * location is not
     *
     * @psalm-external-mutation-free
     */
    public function markThrownAsTemplate(
        string $location_hash,
        string $thrown_class,
        string $template_name,
        string $defining_entity,
    ): void {
        $this->thrown_template_hashes[$location_hash][$thrown_class][$template_name . ':' . $defining_entity] = true;
    }

    /**
     * @param list<array{string, string}> $templates the template's name and defining entity
     * @psalm-mutation-free
     */
    public function isThrownAsTemplate(string $location_hash, string $thrown_class, array $templates): bool
    {
        foreach ($templates as [$template_name, $defining_entity]) {
            if (isset(
                $this->thrown_template_hashes[$location_hash][$thrown_class][$template_name . ':' . $defining_entity],
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array<array-key, CodeLocation>>
     * @psalm-mutation-free
     */
    public function getUncaughtThrows(Context $context): array
    {
        if (!$context->collect_exceptions || !$context->possibly_thrown_exceptions) {
            return [];
        }

        $config = $this->codebase->config;
        $ignored_exceptions = $this->resolveExceptionNames(
            $context->is_global ? $config->ignored_exceptions_in_global_scope : $config->ignored_exceptions,
        );
        $ignored_exceptions_and_descendants = $this->resolveExceptionNames(
            $context->is_global
                ? $config->ignored_exceptions_and_descendants_in_global_scope
                : $config->ignored_exceptions_and_descendants,
        );
        $uncaught_throws = [];

        foreach ($context->possibly_thrown_exceptions as $possibly_thrown_exception => $codelocations) {
            if (isset($ignored_exceptions[strtolower($possibly_thrown_exception)])) {
                continue;
            }

            foreach ($ignored_exceptions_and_descendants as $ignored_exception => $_) {
                try {
                    if (TypeExpander::isOrExtends($this->codebase, $possibly_thrown_exception, $ignored_exception)) {
                        continue 2;
                    }
                } catch (InvalidArgumentException) {
                    // the thrown class is missing
                    continue 2;
                }
            }

            $uncaught_throws[$possibly_thrown_exception] = $codelocations;
        }

        return $uncaught_throws;
    }

    /**
     * The exceptions a config names, by the lowercase name of the class the name or its class_alias() stands for
     *
     * @param array<string, bool> $exceptions
     * @return array<lowercase-string, bool>
     * @psalm-mutation-free
     */
    private function resolveExceptionNames(array $exceptions): array
    {
        $resolved_exceptions = [];

        foreach ($exceptions as $exception => $ignored) {
            $resolved_exceptions[$this->codebase->classlikes->getUnAliasedNameLc($exception)] = $ignored;
        }

        return $resolved_exceptions;
    }

    /**
     * @psalm-mutation-free
     */
    public function getFunctionAnalyzer(string $function_id): ?FunctionAnalyzer
    {
        return $this->function_analyzers[$function_id] ?? null;
    }

    /**
     * The parsed $doc_comment if it is the last docblock of the statement being analyzed, or null
     *
     * @psalm-mutation-free
     */
    public function getParsedDocblock(Doc $doc_comment): ?ParsedDocblock
    {
        // the parser gives an expression that starts a statement its own copy of the comments
        return $this->parsed_doc_comment?->getStartFilePos() === $doc_comment->getStartFilePos()
            && $this->parsed_doc_comment->getText() === $doc_comment->getText()
            ? $this->parsed_docblock
            : null;
    }

    /**
     * The type aliases the docblocks of the statements see: those of the class-like the statements are written in (not
     * the class a closure is bound to), over those of the file, which hold the aliases of all its class-likes
     *
     * @return array<string, TypeAlias>
     */
    public function getTypeAliases(): array
    {
        $file_storage = $this->codebase->file_storage_provider->get($this->getFilePath());
        $fq_class_name = $this->getClassLikeAnalyzer()?->getFQCLN();
        $classlike_type_aliases = $fq_class_name !== null
            ? $file_storage->classlike_type_aliases[strtolower($fq_class_name)] ?? []
            : [];

        if ($classlike_type_aliases === []) {
            return $file_storage->type_aliases;
        }

        return [...$file_storage->type_aliases, ...$classlike_type_aliases];
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getFQCLN(): ?string
    {
        return $this->fake_this_class ?: $this->source_fqcln;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function setFQCLN(string $fake_this_class): void
    {
        $this->fake_this_class = $fake_this_class;
    }

    /**
     * The templates the analysed code can name, and also, in a trait method, those of the class using the trait
     *
     * @psalm-mutation-free
     * @return array<string, array<string, Union>>
     */
    public function getTemplateTypeMapInScope(): array
    {
        $template_types = $this->getTemplateTypeMap() ?? [];

        $source = $this->source;
        while ($source instanceof FunctionLikeAnalyzer || $source instanceof self) {
            $source = $source->getSource();
        }

        if ($source instanceof TraitAnalyzer) {
            foreach ($source->getUsingClassTemplateTypes() as $param_name => $type_map) {
                $template_types[$param_name] = ($template_types[$param_name] ?? []) + $type_map;
            }
        }

        return $template_types;
    }

    /**
     * The node types as seen from outside the analysis of this function-like
     * (plugins, return type providers): the same types as `$this->node_data`,
     * with every class-template type variable resolved to the shape inferred
     * at its construction site, since consumers out there only know arrays and
     * objects. The analysis itself keeps reading `$this->node_data`, where the
     * variables stay live so later calls can still constrain them.
     *
     * When `$this->node_data` is replaced, a view of the current provider is
     * built on every call.
     *
     * @psalm-mutation-free
     */
    #[Override]
    public function getNodeTypeProvider(): NodeTypeProvider
    {
        if ($this->node_type_view->isViewOf($this->node_data)) {
            return $this->node_type_view;
        }

        return new TypeVariableResolvingNodeTypeProvider(
            $this->node_data,
            $this->type_variable_tracker,
            $this->codebase,
        );
    }

    public function getFullyQualifiedFunctionMethodOrNamespaceName(): ?string
    {
        if ($this->source instanceof MethodAnalyzer) {
            $fqcn = $this->getFQCLN();
            $method_name = $this->source->getFunctionLikeStorage($this)->cased_name;
            assert($fqcn !== null && $method_name !== null);

            return "$fqcn::$method_name";
        }

        if ($this->source instanceof FunctionAnalyzer) {
            // a function's cased_name is already namespace-qualified
            $function_name = $this->source->getFunctionLikeStorage($this)->cased_name;
            assert($function_name !== null);

            return $function_name;
        }

        if ($this->source instanceof ClosureAnalyzer) {
            $enclosing_source = $this->source->getSource();

            if ($enclosing_source instanceof self) {
                return $enclosing_source->getFullyQualifiedFunctionMethodOrNamespaceName();
            }
        }

        // class-level code (constants, property defaults, attributes), or top-level code with @psalm-scope-this
        return $this->getFQCLN() ?? $this->getNamespace();
    }
}
