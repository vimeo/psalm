<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Override;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\NodeTable;
use Psalm\Internal\DataFlow\Path;
use Psalm\Internal\Perf;
use Psalm\Issue\TaintedCallable;
use Psalm\Issue\TaintedCookie;
use Psalm\Issue\TaintedCustom;
use Psalm\Issue\TaintedEval;
use Psalm\Issue\TaintedExtract;
use Psalm\Issue\TaintedFile;
use Psalm\Issue\TaintedHeader;
use Psalm\Issue\TaintedHtml;
use Psalm\Issue\TaintedHtmlAttribute;
use Psalm\Issue\TaintedInclude;
use Psalm\Issue\TaintedLdap;
use Psalm\Issue\TaintedLlmPrompt;
use Psalm\Issue\TaintedNosql;
use Psalm\Issue\TaintedRedirect;
use Psalm\Issue\TaintedSSRF;
use Psalm\Issue\TaintedShell;
use Psalm\Issue\TaintedSleep;
use Psalm\Issue\TaintedSql;
use Psalm\Issue\TaintedSystemSecret;
use Psalm\Issue\TaintedTextWithQuotes;
use Psalm\Issue\TaintedTimingComparison;
use Psalm\Issue\TaintedUnserialize;
use Psalm\Issue\TaintedUrlComponent;
use Psalm\Issue\TaintedUrlPath;
use Psalm\Issue\TaintedUrlScheme;
use Psalm\Issue\TaintedUserSecret;
use Psalm\Issue\TaintedXpath;
use Psalm\IssueBuffer;
use Psalm\Progress\Phase;
use Psalm\Progress\Progress;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_column;
use function array_diff_key;
use function array_fill_keys;
use function array_flip;
use function array_keys;
use function array_pop;
use function array_reverse;
use function array_slice;
use function array_unshift;
use function array_values;
use function count;
use function ctype_digit;
use function end;
use function explode;
use function gc_mem_caches;
use function get_object_vars;
use function implode;
use function in_array;
use function ksort;
use function min;
use function pack;
use function preg_match;
use function spl_object_id;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function unpack;

use const PHP_INT_MAX;

use const SORT_STRING;

/**
 * @psalm-type CallSpecializedOverride = array{
 *     cased_body_method_id: string,
 *     body_method_id: string,
 *     storage: MethodStorage,
 *     offsets: list<int>,
 *     variadic_offset: ?int,
 * }
 * @internal
 */
final class TaintFlowGraph extends DataFlowGraph
{
    /**
     * The suffix of the type of an edge converting to a scalar a value that may be an array (see
     * CastAnalyzer::getArrayConversionSuffix()).
     */
    public const ARRAY_CONVERSION_SUFFIX = '-of-array';

    /**
     * How many arrays in one another a secret is followed in, and in how many a plain hash is, as well as a secret if
     * there are more states than MAX_FOLLOWED_STATES, into which the keys of nested arrays combine
     */
    private const MAX_FOLLOWED_KEYS = 3;
    private const MIN_FOLLOWED_KEYS = 1;
    private const MAX_FOLLOWED_STATES = 10_000;

    /**
     * How a secret was followed: into the body of as many function-likes given it, or through a property. One that went
     * further is hardly one to verify, and reaches what is given and holds other values.
     */
    private const FOLLOWED_DIRECTLY = 0;
    private const MAX_FOLLOWED_CALLS = 2;
    private const FOLLOWED_THROUGH_PROPERTY = 3;

    /** The builtin parameters taking what they put in another string, which is no secret as a whole */
    private const REPLACEMENT_PARAMS = ['preg_replace#2', 'str_ireplace#2', 'str_replace#2', 'substr_replace#2'];

    /** The headers compared with hashes that are no secrets */
    private const ETAG_SOURCES = ['$_server[\'http_if_match\']', '$_server[\'http_if_none_match\']'];

    /** The secrets that must not be compared in a time that depends on them */
    public const COMPARED_SECRETS = TaintKind::SECRET_KEY | TaintKind::SYSTEM_SECRET;

    /**
     * The separator DataFlowNode uses to build a specialized node id from its
     * unspecialized base id and specialization key (see DataFlowNode::make()).
     */
    public const SPECIALIZATION_SEPARATOR = ' specialized in ';

    /**
     * The types of paths made of alternatives of steps taken one after another (see TaintFlowAnnotation)
     */
    private const STEPS_REGEX = '/^array(?:key|value)-(?:fetch|assignment)'
        . '(?:[+|]array(?:key|value)-(?:fetch|assignment))+$/D';

    /**
     * How many nested calls the search for the generators what is sent can be sent to matches (see
     * linkGeneratorSends()): recursive calls nest without end.
     */
    private const GENERATOR_SEND_CALL_DEPTH = 8;

    /**
     * Max distinct call stacks per node in linkGeneratorSends(). Past it, any call matches there:
     * paths through shared functions otherwise multiply the stacks without bound.
     */
    private const GENERATOR_SEND_STACKS = 16;

    /**
     * The nodes, sources and sinks are kept as rows of $table (see NodeTable)
     *
     * @var array<string, string|DataFlowNode>
     */
    private array $sources = [];

    /** @var array<string, string|DataFlowNode> */
    private array $nodes = [];

    /** @var array<string, string|DataFlowNode> */
    private array $sinks = [];

    private NodeTable $table;

    /**
     * Whether the graph keeps its edges once resolved, for --dump-taint-graph to print them
     */
    public bool $keep_edges = false;

    /**
     * Unspecialized ID => (Specialization key => Specialized ID)
     *
     * @var array<string, array<string, string>>
     */
    private array $specializations = [];

    /**
     * Specialization key => true
     *
     * @var array<string, true>
     */
    private array $specialized_calls = [];

    /**
     * The return node id of each generator function-like => the node of what is sent to it (see
     * linkGeneratorSends())
     *
     * @var array<string, DataFlowNode>
     */
    private array $generator_sent_nodes = [];

    /**
     * The node of what is sent to a generator => the parent nodes of that generator (see linkGeneratorSends())
     *
     * @var array<string, array<string, true>>
     */
    private array $generator_sends = [];

    /**
     * The ids of the nodes holding a stream that writes to the response (see OutputStreamTaintAnalyzer). Only used
     * while analysing the function-like they are in, so never merged by addGraph().
     *
     * @var array<string, true>
     */
    private array $output_streams = [];

    /**
     * The sinks of what methods print whose HTML taints aren't sinks if the methods only run from the command line,
     * which is only known once the whole code base is analyzed (see CliOutput::addPrintSink()): sink id => method ids
     *
     * @var array<string, array<string, true>>
     */
    private array $cli_output_sinks = [];

    /**
     * Likewise, the paths into what builtin functions print: from id => to id => method ids
     *
     * @var array<string, array<string, array<string, true>>>
     */
    private array $cli_output_paths = [];

    /**
     * The ids of the nodes holding what all the calls share, such as static properties: what one call leaves in them,
     * any other call may read (see addSharedState())
     *
     * @var array<string, true>
     */
    private array $shared_state = [];

    /**
     * The ids of the nodes of variables assigned a string the analysis knows the start of => that start, for the names
     * of the keyed stores (see TaintStore). Only used while analysing the function-like they are in, so never merged by
     * addGraph().
     *
     * @var array<string, string>
     */
    private array $string_starts = [];

    /**
     * The ids of the nodes holding prepared statements => the nodes of those statements, which the values given to
     * the statements' placeholders go through (see DatabaseTaints). Only used while analysing the function-like they
     * are in, so never merged by addGraph().
     *
     * @var array<string, array<string, DataFlowNode>>
     */
    private array $database_statements = [];

    /**
     * The ids of the nodes of hosts parse_url() took from a URL (`parse_url($url, PHP_URL_HOST)`) => the id of the
     * variable holding the URL and the ids of the nodes it held then (see UrlHosts). Only used while analysing the
     * function-like they are in, so never merged by addGraph().
     *
     * @var array<string, array{string, list<string>}>
     */
    private array $url_hosts = [];

    /**
     * The ids of the nodes holding the result of a validation => what it validated (see TaintValidations). Only used
     * while analysing the function-like they are in, so never merged by addGraph().
     *
     * @var array<string, list<array{string, list<string>, int, 'validator'|'violations'}>>
     */
    private array $taint_validations = [];

    /**
     * The validations each call (its file and position) is the result of, by the variable validated, which plugins
     * record before the analysis gives the value of the call its nodes: analysing the call again replaces them
     *
     * @var array<string, array<string, array{string, list<string>, int, 'validator'|'violations'}>>
     */
    private array $taint_validations_of_calls = [];

    /**
     * The ids of the nodes holding a canonical path, which realpath() returned (see CanonicalPaths). Only used while
     * analysing the function-like they are in, so never merged by addGraph().
     *
     * @var array<string, true>
     */
    private array $canonical_paths = [];

    /**
     * The ids of the nodes of variables assigned an empty array, whose items the next item assigned starts the start
     * of (see TaintStore::recordItemAssignment()), and only used while analysing the function-like they are in
     *
     * @var array<string, true>
     */
    private array $empty_arrays = [];

    /**
     * Scope key => (node id => true) for outer array nodes created by ArrayAnalyzer whose taint is
     * completely represented by nested parent nodes on the array's keys/values (see
     * markNestedTaintNode()). Only used while analysing, so never serialized nor merged by
     * addGraph().
     *
     * @var array<string, array<string, true>>
     */
    private array $nested_taint_nodes = [];

    /**
     * Scope key => (node id => true) for nodes whose nested-only tracking has been explicitly
     * invalidated and must not be re-marked on the same item or in a later analysis pass. Only
     * used while analysing, so never serialized nor merged by addGraph().
     *
     * @var array<string, array<string, true>>
     */
    private array $invalidated_nested_taint_nodes = [];

    /**
     * Per-scope reverse index of incoming edges recorded for tracked scopes while nested taint
     * tracking is active: target scope key => (to node id => (from node id => true)). Cleared
     * when top-level file analysis finishes (except retained trait-declaring files). Never
     * serialized nor merged by addGraph().
     *
     * @var array<string, array<string, array<string, true>>>
     */
    private array $nested_taint_incoming = [];

    /**
     * Per-scope genuine ArrayAnalyzer creation edges recorded inside
     * beginNestedTaintLeafCreation(): target scope key => (leaf node id => (from node id => true)).
     * Cleared alongside $nested_taint_incoming. Never serialized nor merged by addGraph().
     *
     * @var array<string, array<string, array<string, true>>>
     */
    private array $nested_taint_leaf_creation_edges = [];

    /**
     * Active nested taint tracking scopes by scope key (scope key => nesting count). Never
     * serialized nor merged by addGraph().
     *
     * @var array<string, int>
     */
    private array $active_nested_taint_files = [];

    /**
     * Trait-declaring file scopes whose per-scope nested taint maps are retained across using
     * classes. Never serialized nor merged by addGraph().
     *
     * @var array<string, true>
     */
    private array $retained_nested_taint_files = [];

    /**
     * Scopes whose per-scope nested taint maps have already been cleared after top-level analysis
     * finished. Value is whether all edges into the scope were observed while tracked (false if
     * unindexed or targeted while cleared). Never serialized nor merged by addGraph().
     *
     * @var array<string, bool>
     */
    private array $cleared_nested_taint_files = [];

    /**
     * Scope key => (leaf node id => true) for array-literal leaf nodes that received a non-creation
     * incoming edge while tracked. Preserved across scope clearing so re-included files still
     * reject disqualified leaves without falsely rejecting prior clean creation edges. Never
     * serialized nor merged by addGraph().
     *
     * @var array<string, array<string, true>>
     */
    private array $disqualified_nested_taint_leaves = [];

    /**
     * Re-entered scopes whose prior pass(es) observed all incoming edges while tracked, so leaf
     * checks can trust $disqualified_nested_taint_leaves plus the current pass incoming index.
     * Never serialized nor merged by addGraph().
     *
     * @var array<string, true>
     */
    private array $reentered_indexed_nested_taint_files = [];

    /**
     * Source scope key => (node id => true) for local nodes that propagated via '=' or
     * 'arrayvalue-overwrite-*' into a different file scope; evaluated before the source scope is
     * cleared so re-included files still recognize clean arrays passed from cleared callers.
     * Never serialized nor merged by addGraph().
     *
     * @var array<string, array<string, true>>
     */
    private array $cross_scope_nested_taint_candidates = [];

    /**
     * Cleared scope key => (node id => true) for cross-scope nodes verified as nested-taint nodes
     * when their scope finished. Invalidated if the scope is targeted while cleared, re-entered,
     * or merged via addGraph(). Never serialized nor merged by addGraph().
     *
     * @var array<string, array<string, true>>
     */
    private array $preserved_nested_taint_nodes = [];

    /**
     * Cleared scope key => (leaf node id => true) for clean array-literal leaves from scopes that
     * may be re-included, restored on indexed re-entry so pass-1 leaves not re-created in pass 2
     * stay recognized. Invalidated if targeted while cleared or merged via addGraph(). Never
     * serialized nor merged by addGraph().
     *
     * @var array<string, array<string, true>>
     */
    private array $preserved_nested_taint_leaves = [];

    /**
     * Scopes analyzed inside a nested include/require (or inherited-body trait) scope, deferred
     * for clearing until the enclosing top-level analysis finishes: scope key => whether the scope
     * may be re-included (preserve clean leaves on clear). Never serialized nor merged by
     * addGraph().
     *
     * @var array<string, bool>
     */
    private array $pending_cleared_nested_taint_files = [];

    /**
     * Scopes whose local assignment nodes received an edge while inactive or were re-entered after
     * clearing, so the first query lazily rebuilds $nested_taint_incoming (or scans $forward_edges
     * outside tracking). Never serialized nor merged by addGraph().
     *
     * @var array<string, true>
     */
    private array $unindexed_nested_taint_files = [];

    /**
     * Nesting depth of active nested taint tracking scopes. Never serialized nor merged by
     * addGraph().
     */
    private int $nested_taint_tracking_depth = 0;

    /**
     * Whether $nested_taint_incoming has observed all graph edges added since the graph was empty
     * (false if edges were added outside tracking or merged via addGraph()). Never serialized nor
     * merged by addGraph().
     */
    private bool $nested_taint_incoming_complete = false;

    /**
     * Node id currently receiving genuine array-creation edges from ArrayAnalyzer, or null outside
     * beginNestedTaintLeafCreation(). Never serialized nor merged by addGraph().
     */
    private ?string $creating_nested_taint_leaf_id = null;

    /**
     * Current inherited-method body suffix active for nested taint tracking (see
     * InheritedMethodTaints::analyzeBody()), or null outside inherited-body analysis. Never
     * serialized nor merged by addGraph().
     */
    private ?string $nested_taint_body_suffix = null;

    /**
     * Saved outer $nested_taint_body_suffix values for nested inherited-body analyses. Never
     * serialized nor merged by addGraph().
     *
     * @var list<?string>
     */
    private array $nested_taint_body_suffix_stack = [];

    /**
     * The ids of the nodes the virtual calls of a method would dispatch to its overrides through, when no class
     * extending its class overrides it (see MethodCallReturnTypeFetcher::getReturnDispatchNode()): not added, so that
     * the calls don't go to a node going nowhere, but remembered, so that they don't look for the overrides again. Only
     * used while analysing, so never merged by addGraph().
     *
     * @var array<string, true>
     */
    private array $empty_dispatches = [];

    /**
     * The comparisons taking a time that depends on what they compare: for each of their operands, the id and row
     * (see NodeTable) of its sink, only added to the graph if the operand must not be compared that way (see
     * connectTimingComparisons())
     *
     * @var array<string, string|DataFlowNode>
     */
    private array $comparison_operands = [];

    /**
     * What flows into the operands of $comparison_operands: operand => id of the node => types of the paths
     *
     * @var array<string, array<string, non-empty-list<string>>>
     */
    private array $comparison_paths = [];

    /**
     * The operand each of $comparison_operands is compared with
     *
     * @var array<string, string>
     */
    private array $compared_operands = [];

    /**
     * The results of functions computing hashes, by the id of their node: the function, whether the hash is a secret,
     * and the row of the sink of what is hashed and the ids of what flows there
     *
     * @var array<string, array{
     *     function: string,
     *     is_secret: bool,
     *     data: array{string, string|DataFlowNode, list<string>}|null,
     * }>
     */
    private array $hashes = [];

    /**
     * The sinks connectTimingComparisons() added => the comparisons they are of, as their first operands, and what of
     * them the sink is: an operand, or what a function computes the hash of an operand with
     *
     * @var array<string, list<array{string, string}>>
     */
    private array $timing_sinks = [];

    /**
     * The first flows that reached the sinks of the comparisons, by their first operands, what of them the sink is
     * (see $timing_sinks), and whether a secret or user input
     *
     * @var array<string, array<string, array<'secret'|'input', array{DataFlowNode, DataFlowNode}>>>
     */
    private array $timing_flows = [];

    /**
     * The comparisons of secrets followed to them without resolving the taints: first operand => the operand, the id
     * and row (see NodeTable) of the node of the secret, the function computing it, if a hash, and the nodes the walk
     * went through from it to the operand, with the types of the paths into them
     *
     * @var array<string, array{string, string, string|DataFlowNode, string|null, list<array{string, string}>}>
     */
    private array $compared_secrets = [];

    /**
     * The overrides specialized by call that the virtual calls of a method dispatch to through nodes of each call's
     * own, by the id of the node the calls dispatch to the other overrides through (see
     * MethodCallReturnTypeFetcher::getReturnDispatchNode()): the ids of the body of each (see
     * FunctionLikeAnalyzer::getBodyMethodId()), its storage, and for an argument the offsets of the parameters taking
     * it, with the offset of the variadic parameter of the override taking the arguments after its first. Found once,
     * only used while analysing, so never serialized nor merged by addGraph().
     *
     * @var array<string, list<CallSpecializedOverride>>
     */
    private array $call_specialized_dispatches = [];

    /**
     * The ids of the nodes of the streams that hold what is written to them (see MemoryStreamTaints), by the path of
     * the file opening them. Only used while analysing, so never serialized nor merged by addGraph().
     *
     * @var array<string, list<string>>
     */
    private array $memory_streams = [];

    /**
     * Call sites specialized speculatively, before knowing whether the callee is pure:
     * specialization key => (function-like node of the callee => true)
     *
     * @var array<string, array<string, true>>
     */
    private array $speculative_calls = [];

    /**
     * Speculatively specialized call sites of a callee that turned out not to be pure,
     * which are resolved as if they were not specialized: specialization key => true
     *
     * @var array<string, true>
     */
    private array $despecialized_calls = [];

    /**
     * The callees of $despecialized_calls that aren't pure: lowercase function-like id => true
     *
     * @var array<string, true>
     */
    private array $impure_functions = [];

    /**
     * @psalm-capabilities read-props
     */
    public function __construct()
    {
        $this->table = new NodeTable();
    }

    /**
     * Whether the taint nodes of a call to $storage at $call_location are specialized to the call site,
     * so that taint flowing into one call does not flow out of the other calls.
     *
     * This is sound only for callees that are pure: a function-like with a side effect could store the
     * taint somewhere it is read back by another call. Function-likes marked pure (or with
     * `@psalm-taint-specialize`) are always specialized. The purity of an unannotated project
     * function-like is only known once the whole codebase has been analysed (see
     * {@see MutationLevelResolver}), so its calls are specialized speculatively when it cannot be
     * overridden, and resolved as unspecialized calls if it turns out not to be pure
     * (see {@see self::despecializeImpureCalls()}).
     */
    public static function isCallSpecialized(
        ?self $graph,
        Codebase $codebase,
        FunctionLikeStorage $storage,
        CodeLocation $call_location,
    ): bool {
        if ($storage->specialize_call) {
            return true;
        }

        // a builtin has no body: the taints flow through each of its calls as its declaration says, whether it is
        // pure or not (`reset()` moves the pointer of the array it returns an element of), unless its calls return
        // what was given to the others
        if ($storage->builtin) {
            return $storage instanceof MethodStorage
                || $storage->cased_name === null
                || !InternalCallMapHandler::keepsStateBetweenCalls($storage->cased_name);
        }

        if ($graph === null) {
            return false;
        }

        $function_node_id = self::getSpeculativelySpecializedCallee($codebase, $storage);

        if ($function_node_id === null) {
            return false;
        }

        $graph->speculative_calls[DataFlowNode::getSpecializationKey($call_location)][$function_node_id] = true;

        return true;
    }

    /**
     * The function-like node of $storage if its calls are specialized speculatively (see isCallSpecialized()).
     *
     * @psalm-capabilities read-props
     */
    public static function getSpeculativelySpecializedCallee(Codebase $codebase, FunctionLikeStorage $storage): ?string
    {
        if ($storage->specialize_call
            || $storage->builtin
            || $storage->has_mutations_annotation
            || $storage->location === null
            || !$codebase->config->isInProjectDirs($storage->location->file_path)
        ) {
            return null;
        }

        if ($storage instanceof MethodStorage) {
            // `@method` pseudo-methods have no defining class, nor a body whose purity could be inferred
            if ($storage->cased_name === '__construct'
                || $storage->defining_fqcln === null
                || $storage->defining_fqcln === ''
            ) {
                return null;
            }

            // an override could have side effects even if this implementation doesn't
            if ($storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
                && !$storage->final
                && !$codebase->classlike_storage_provider->get($storage->defining_fqcln)->final
            ) {
                return null;
            }
        }

        return CodeUseGraph::functionLikeNodeForStorage($storage);
    }

    /**
     * The node as it would be without a speculative specialization: speculative specializations
     * only concern taints, so the variable use graph (see {@see VariableUseGraph}) keeps the nodes
     * it had before.
     *
     * @psalm-mutation-free
     */
    public function withoutSpeculativeSpecialization(DataFlowNode $node): DataFlowNode
    {
        if ($node->unspecialized_id === null
            || $node->specialization_key === null
            || !isset($this->speculative_calls[$node->specialization_key])
        ) {
            return $node;
        }

        return $node->withSpecialization($node->unspecialized_id, null, null, $node->context);
    }

    /**
     * Whether every non-empty branch of $type carries its taint through parent nodes nested inside
     * its array keys or values (so outer parent nodes on $type can be suppressed safely without
     * losing taint).
     *
     * @psalm-pure
     */
    public static function hasNestedParentNodes(Union $type): bool
    {
        if ($type->containsFromTypeVariable()) {
            return false;
        }

        $has_nested = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type->isFromTypeVariable()) {
                return false;
            }

            if ($atomic_type instanceof TKeyedArray) {
                $disjoint_shapes = $atomic_type->disjoint_shapes ?? $atomic_type->disjoint_shapes_beside_empty;
                $shapes = $disjoint_shapes ?? [$atomic_type];

                foreach ($shapes as $shape) {
                    $shape_state = self::keyedArrayHasNestedParentNodes($shape);
                    if ($shape_state === false) {
                        return false;
                    }

                    if ($shape_state === true) {
                        $has_nested = true;
                    }
                }
            } elseif ($atomic_type instanceof TArray) {
                if ($atomic_type->type_params[0]->isNever()) {
                    continue;
                }

                $params_state = self::arrayTypeParamsHasNestedParentNodes($atomic_type->type_params);
                if ($params_state === false) {
                    return false;
                }

                if ($params_state === true) {
                    $has_nested = true;
                }
            } else {
                return false;
            }
        }

        return $has_nested;
    }

    /**
     * Returns true if the shape carries nested parent nodes for all non-literal parts, null if it
     * only holds specific literals/null (so it cannot carry untracked outer taint), or false if
     * some non-literal part lacks nested parent nodes.
     *
     * @psalm-pure
     */
    private static function keyedArrayHasNestedParentNodes(TKeyedArray $shape): ?bool
    {
        if ($shape->isFromTypeVariable()) {
            return false;
        }

        $has_nested = false;

        foreach ($shape->properties as $property_type) {
            if ($property_type->parent_nodes || self::hasNestedParentNodes($property_type)) {
                $has_nested = true;
            } elseif ($property_type->isFromTypeVariable()
                || (!$property_type->allSpecificLiterals() && !$property_type->isNull())
            ) {
                return false;
            }
        }

        $type_params = $shape->fallback_params;
        if ($type_params !== null && !$type_params[0]->isNever()) {
            $params_state = self::arrayTypeParamsHasNestedParentNodes($type_params);
            if ($params_state === false) {
                return false;
            }

            if ($params_state === true) {
                $has_nested = true;
            }
        }

        return $has_nested ? true : null;
    }

    /**
     * @param array{Union, Union} $type_params
     * @psalm-pure
     */
    private static function arrayTypeParamsHasNestedParentNodes(array $type_params): ?bool
    {
        $has_nested = false;

        if ($type_params[0]->parent_nodes || self::hasNestedParentNodes($type_params[0])) {
            $has_nested = true;
        } elseif ($type_params[0]->isFromTypeVariable()
            || (!$type_params[0]->isInt() && !$type_params[0]->allSpecificLiterals())
        ) {
            return false;
        }

        if ($type_params[1]->parent_nodes || self::hasNestedParentNodes($type_params[1])) {
            $has_nested = true;
        } elseif ($type_params[1]->isFromTypeVariable()
            || (!$type_params[1]->allSpecificLiterals() && !$type_params[1]->isNull())
        ) {
            return false;
        }

        return $has_nested ? true : null;
    }

    /**
     * Adds paths into $node from the parent nodes found in the array keys and values of $type,
     * at any depth, as the array assignments that put them there. Returns whether it added any.
     *
     * A value without parent nodes of its own carries its taint in those of its array keys and
     * values: an array fetch from it takes the parent nodes of the fetched value. Once $node is
     * made a parent node of such a value, the fetch goes through $node instead, which these
     * paths keep leading to the same taint.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addPathsFromNestedParentNodes(DataFlowNode $node, Union $type, CodeLocation $location): bool
    {
        $added = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                foreach ($atomic_type->properties as $key => $property_type) {
                    $added = $this->addPathsFromParentNodes(
                        $node,
                        $property_type,
                        'arrayvalue-assignment-\'' . $key . '\'',
                        $location,
                    ) || $added;
                }

                $type_params = $atomic_type->fallback_params;
            } elseif ($atomic_type instanceof TArray) {
                $type_params = $atomic_type->type_params;
            } else {
                continue;
            }

            if ($type_params !== null) {
                $added = $this->addPathsFromParentNodes($node, $type_params[0], 'arraykey-assignment', $location)
                    || $added;
                $value_path_type = $type_params[0]->isInt()
                    ? 'arrayvalue-assignment-' . self::INTEGER_KEY
                    : 'arrayvalue-assignment';
                $added = $this->addPathsFromParentNodes($node, $type_params[1], $value_path_type, $location)
                    || $added;
            }
        }

        return $added;
    }

    /**
     * Adds paths of type $path_type into $node from the parent nodes of $type, or else from those
     * nested in it (see addPathsFromNestedParentNodes()). Returns whether it added any.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function addPathsFromParentNodes(
        DataFlowNode $node,
        Union $type,
        string $path_type,
        CodeLocation $location,
    ): bool {
        if ($type->parent_nodes) {
            foreach ($type->parent_nodes as $parent_node) {
                // a parent node shared across multiple keys (e.g. a non-list shape's combined int values) needs
                // a path variant so later keys don't overwrite the earlier key's assignment edge
                $existing = $this->forward_edges[$parent_node->id][$node->id] ?? null;
                if ($existing !== null && $existing->type !== $path_type) {
                    $variant_node = DataFlowNode::getForPathVariant($parent_node->id, $parent_node, $path_type);
                    $this->addNode($variant_node);
                    $this->addPath($parent_node, $variant_node, $path_type);
                    $this->addPath($variant_node, $node, '=');
                } else {
                    $this->addPath($parent_node, $node, $path_type);
                }
            }

            return true;
        }

        $nested_node = DataFlowNode::getForAssignment($node->label . ' ' . $path_type, $location);

        if (!$this->addPathsFromNestedParentNodes($nested_node, $type, $location)) {
            return false;
        }

        $this->addNode($nested_node);
        $this->addPath($nested_node, $node, $path_type);

        return true;
    }

    /**
     * Resolves the speculatively specialized call sites of callees that turned out not to be pure
     * (or whose purity is unknown) as unspecialized calls.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function despecializeImpureCalls(Codebase $codebase): void
    {
        if (!$this->speculative_calls) {
            return;
        }

        $mutation_levels = $codebase->code_use_graph->getMutationLevels();

        foreach ($this->speculative_calls as $specialization_key => $callees) {
            foreach ($callees as $function_node_id => $_) {
                // A callee that only reads what other calls can see too (properties, globals) can't pass what one
                // call gives it to another: its call stays specialized, and what it reads still flows out of all
                // its calls (see the exits reached through shared state in TaintFlowResolution). What it writes
                // through its by-reference parameters only reaches the variables of the call passing them, like
                // its return (see ArgumentsAnalyzer::getByRefParamOutNode()).
                if ((($mutation_levels[$function_node_id] ?? Capabilities::ALL)
                        & ~(Capabilities::READ_PROPS | Capabilities::READ_GLOBALS | Capabilities::WRITE_REFS)) !== 0
                ) {
                    $this->despecialized_calls[$specialization_key] = true;
                    $function_id = CodeUseGraph::getMemberId($function_node_id);

                    if ($function_id !== null) {
                        $this->impure_functions[$function_id] = true;
                    }
                }
            }
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function addNode(DataFlowNode $node): void
    {
        $this->nodes[$node->id] = $this->table->encode($node);

        if ($node->unspecialized_id !== null) {
            /** @var string $node->specialization_key */
            $this->specialized_calls[$node->specialization_key] = true;
            $this->specializations[$node->unspecialized_id][$node->specialization_key] = $node->id;
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function hasNode(DataFlowNode $node): bool
    {
        return isset($this->nodes[$node->id]);
    }

    /**
     * Leaves out the paths no taint goes through, and those to the uses only the variable use
     * graph tracks: the analysis adds every path to the data flow graph, whichever graphs it
     * builds, so that types get the same parent nodes either way.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function addPath(
        DataFlowNode $from,
        DataFlowNode $to,
        string $path_type,
        int $added_taints = 0,
        int $removed_taints = 0,
        int $position_removed_taints = 0,
        int $restored_taints = 0,
    ): void {
        if ($removed_taints === TaintKind::ALL
            || $to->id === DataFlowNode::getForVariableUse()->id
            || $to->id === DataFlowNode::getForClosureUse()->id
        ) {
            return;
        }

        // a key or a name in a path type can have a + too
        $is_steps_path = str_contains($path_type, '+') && preg_match(self::STEPS_REGEX, $path_type) === 1;
        $to_id = $to->id;
        $to_file = $to->code_location?->file_path;

        if ($this->nested_taint_tracking_depth === 0 && $this->nested_taint_incoming_complete) {
            $this->nested_taint_incoming_complete = false;
        }

        if ($to_file !== null && DataFlowNode::isLocalAssignmentId($to_id)) {
            $to_scope = $this->getNestedTaintScopeKey($to_file);
            if ($this->nested_taint_body_suffix !== null && !str_ends_with($to_id, $this->nested_taint_body_suffix)) {
                if (isset($this->cleared_nested_taint_files[$to_file])) {
                    $this->cleared_nested_taint_files[$to_file] = false;
                } elseif (isset($this->nested_taint_nodes[$to_file][$to_id])) {
                    $this->removeNestedTaintNode($to_file, $to_id);
                    $this->invalidated_nested_taint_nodes[$to_file][$to_id] = true;
                }
                unset(
                    $this->preserved_nested_taint_nodes[$to_file],
                    $this->preserved_nested_taint_leaves[$to_file],
                );
            }
            if (isset($this->cleared_nested_taint_files[$to_scope])) {
                $this->cleared_nested_taint_files[$to_scope] = false;
                unset(
                    $this->preserved_nested_taint_nodes[$to_scope],
                    $this->preserved_nested_taint_leaves[$to_scope],
                );
            } elseif (!$this->isNestedTaintFileTracked($to_scope)) {
                $this->unindexed_nested_taint_files[$to_scope] = true;
                unset(
                    $this->preserved_nested_taint_nodes[$to_scope],
                    $this->preserved_nested_taint_leaves[$to_scope],
                );
            } elseif ($is_steps_path) {
                $this->removeNestedTaintNode($to_scope, $to_id);
                if ($this->nested_taint_tracking_depth > 0 || $this->nested_taint_nodes !== []) {
                    $this->invalidated_nested_taint_nodes[$to_scope][$to_id] = true;
                }
            } elseif ($from->id !== $to_id) {
                if ($this->nested_taint_tracking_depth > 0) {
                    $this->nested_taint_incoming[$to_scope][$to_id][$from->id] = true;

                    if ($added_taints === 0
                        && $restored_taints === 0
                        && self::isNestedTaintPropagationPathType($path_type)
                    ) {
                        $from_file = $from->code_location?->file_path;
                        if ($from_file !== null
                            && $from_file !== $to_file
                            && DataFlowNode::isLocalAssignmentId($from->id)
                        ) {
                            $from_scope = $this->getNestedTaintScopeKey($from_file);
                            if ($this->isNestedTaintFileTracked($from_scope)) {
                                $this->cross_scope_nested_taint_candidates[$from_scope][$from->id] = true;
                            }
                        }
                    }
                }

                $is_leaf_creation_edge = $this->creating_nested_taint_leaf_id === $to_id
                    && $added_taints === 0
                    && $restored_taints === 0;

                if ($is_leaf_creation_edge) {
                    $this->nested_taint_leaf_creation_edges[$to_scope][$to_id][$from->id] = true;
                } else {
                    if (isset($this->nested_taint_leaf_creation_edges[$to_scope][$to_id][$from->id])) {
                        unset($this->nested_taint_leaf_creation_edges[$to_scope][$to_id][$from->id]);
                        if ($this->nested_taint_leaf_creation_edges[$to_scope][$to_id] === []) {
                            unset($this->nested_taint_leaf_creation_edges[$to_scope][$to_id]);
                        }
                    }

                    if ($this->nested_taint_tracking_depth > 0 && self::isArrayLiteralLeafNodeId($to_id)) {
                        $this->disqualified_nested_taint_leaves[$to_scope][$to_id] = true;
                    }

                    if (isset($this->nested_taint_nodes[$to_scope][$to_id])) {
                        $this->removeNestedTaintNode($to_scope, $to_id);
                        $this->invalidated_nested_taint_nodes[$to_scope][$to_id] = true;
                    }
                }
            }
        }

        if ($is_steps_path) {
            // each step leads to a node of its own, as two nodes have one path
            foreach (explode('|', $path_type) as $steps) {
                $step_node = $from;

                foreach (explode('+', $steps) as $step) {
                    $next_node = DataFlowNode::getForPathVariant($step_node->id, $step_node, $step);
                    $this->addNode($next_node);
                    parent::addPath($step_node, $next_node, $step);
                    $step_node = $next_node;
                }

                parent::addPath(
                    $step_node,
                    $to,
                    '=',
                    $added_taints,
                    $removed_taints,
                    $position_removed_taints,
                    $restored_taints,
                );
            }

            return;
        }

        parent::addPath(
            $from,
            $to,
            $path_type,
            $added_taints,
            $removed_taints,
            $position_removed_taints,
            $restored_taints,
        );
    }

    /**
     * Adds a path between two nodes from the graph of another worker (see addGraph()), which may have added
     * one already, from another file: then a flow can take either. Whichever came first, so that the
     * resolution doesn't depend on the order the workers' graphs are merged in. (The analysis of a file adds
     * a path again to replace it, e.g. with the taints a call escapes: see addPath().)
     *
     * Two paths of the same type are merged into one: a flow keeps the taints either keeps, and gets those
     * either adds or gives back. Two paths of different types aren't: they handle open assignments differently (see
     * shouldIgnoreFetch()). The one of the first type stays, and the other goes through a node of its own.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function mergePath(string $from_id, string|DataFlowNode|null $from, string $to_id, Path $path): void
    {
        $existing = $this->forward_edges[$from_id][$to_id] ?? null;

        if ($existing === null) {
            $this->forward_edges[$from_id][$to_id] = $path;

            return;
        }

        if ($existing->type === $path->type) {
            $this->forward_edges[$from_id][$to_id] = $this->getPath(
                $path->type,
                min($existing->length, $path->length),
                ($existing->added_taints & ~$existing->removed_taints) | ($path->added_taints & ~$path->removed_taints),
                $existing->removed_taints & $path->removed_taints,
                $existing->restored_taints | $path->restored_taints,
            );

            return;
        }

        [$kept, $moved] = strcmp($existing->type, $path->type) < 0 ? [$existing, $path] : [$path, $existing];

        $this->forward_edges[$from_id][$to_id] = $kept;

        // see DataFlowNode::getForPathVariant()
        $variant_id = $from_id . ' via ' . $moved->type;
        $this->nodes[$variant_id] = $this->table->getPathVariant($from_id, $from, $moved->type);
        $this->mergePath($from_id, $from, $variant_id, $moved);
        $this->forward_edges[$variant_id][$to_id] = $this->getPath('=', 0);
    }

    /**
     * Records that the generators of the function-like with the return node $return_node get what is sent to
     * them through $sent_node.
     *
     * @psalm-external-mutation-free
     */
    public function addGenerator(DataFlowNode $return_node, DataFlowNode $sent_node): void
    {
        $this->generator_sent_nodes[$return_node->id] = $sent_node;
    }

    /**
     * Records that what flows into $sent_node is sent to the generator with the parent nodes $generator_nodes.
     *
     * @param array<string, DataFlowNode> $generator_nodes
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addGeneratorSend(DataFlowNode $sent_node, array $generator_nodes): void
    {
        $this->nodes[$sent_node->id] = $this->table->encode($sent_node);

        foreach ($generator_nodes as $generator_node) {
            $this->generator_sends[$sent_node->id][$generator_node->id] = true;
        }
    }

    /**
     * The taints of a source, or those an escape removes: what a system secret goes into, such as a hash, is no less
     * secret. Complements list what they leave out.
     *
     * @psalm-pure
     */
    public static function withSecretKeys(int $taints): int
    {
        return $taints > 0 && ($taints & TaintKind::SYSTEM_SECRET) !== 0 ? $taints | TaintKind::SECRET_KEY : $taints;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addSource(DataFlowNode $node): void
    {
        $taints = self::withSecretKeys($node->taints);
        if ($taints !== $node->taints) {
            $node = $node->setTaints($taints);
        }

        $this->sources[$node->id] = $this->table->encode($node);
        if ($node->code_location !== null) {
            $file_path = $node->code_location->file_path;
            $scope_key = $this->getNestedTaintScopeKey($file_path);
            $this->removeNestedTaintNode($scope_key, $node->id);
            $this->invalidatePreservedNestedTaintScope($scope_key, $node->id);
            if ($scope_key !== $file_path) {
                $this->removeNestedTaintNode($file_path, $node->id);
                $this->invalidatePreservedNestedTaintScope($file_path, $node->id);
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function isSource(DataFlowNode $node): bool
    {
        return isset($this->sources[$node->id]);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addSink(DataFlowNode $node): void
    {
        $row = $this->table->encode($node);
        $this->sinks[$node->id] = $row;
        // in the rare case the sink is the _next_ node, this is necessary
        $this->nodes[$node->id] = $row;
    }

    /**
     * Records that the sink prints what the method prints (see $cli_output_sinks)
     *
     * @psalm-external-mutation-free
     */
    public function addCliOutputSink(string $sink_id, string $method_id): void
    {
        $this->cli_output_sinks[$sink_id][$method_id] = true;
    }

    /**
     * Records that the path goes into what the method prints (see $cli_output_paths)
     *
     * @psalm-external-mutation-free
     */
    public function addCliOutputPath(string $from_id, string $to_id, string $method_id): void
    {
        $this->cli_output_paths[$from_id][$to_id][$method_id] = true;
    }

    /**
     * Removes the HTML taints of the sinks and paths of what only the methods only running from the command line print
     */
    private function removeCliOutputTaints(Codebase $codebase): void
    {
        if ($this->cli_output_sinks === [] && $this->cli_output_paths === []) {
            return;
        }

        $cli_only_methods = CliOutput::getCliOnlyMethods($codebase);
        if ($cli_only_methods === []) {
            return;
        }

        foreach ($this->cli_output_sinks as $sink_id => $method_ids) {
            if (isset($this->sinks[$sink_id]) && array_diff_key($method_ids, $cli_only_methods) === []) {
                $sink = $this->table->decode($sink_id, $this->sinks[$sink_id]);
                $this->addSink($sink->setTaints($sink->taints & ~CliOutput::HTML_TAINTS));
            }
        }

        $removed_taints = CliOutput::HTML_TAINTS | TaintShadows::of(CliOutput::HTML_TAINTS);
        foreach ($this->cli_output_paths as $from_id => $paths) {
            foreach ($paths as $to_id => $method_ids) {
                $path = $this->forward_edges[$from_id][$to_id] ?? null;
                if ($path !== null && array_diff_key($method_ids, $cli_only_methods) === []) {
                    $this->forward_edges[$from_id][$to_id] = $this->getPath(
                        $path->type,
                        $path->length,
                        $path->added_taints,
                        $path->removed_taints | $removed_taints,
                        $path->restored_taints,
                    );
                }
            }
        }
    }

    /**
     * What flows into an element of a property bag (see PropertyBagTaints) loses the taints a value of the type the
     * array property declares for it can't hold (see Union::getTaintsToRemove()), whichever way it gets there: a write
     * of the element, a flow of a method setting properties by name, a copy of all the properties of another object...
     * With `@var array{id: int|string|null, ...<string, mixed>}` on the property bag, the property `id` doesn't carry
     * what only an array or an object can. Only the paths into that property lose them: the other properties of the
     * class, and the node of any of its properties (`Class::$*`), keep theirs.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function removeTaintsPropertyTypesCantHold(Codebase $codebase): void
    {
        $input_taints = $codebase->getInputTaints();
        $removed_taints_by_node = [];

        foreach ($this->forward_edges as $from_id => $destinations) {
            foreach ($destinations as $to_id => $path) {
                if (!isset($removed_taints_by_node[$to_id])) {
                    $removed_taints_by_node[$to_id] = self::getTaintsPropertyTypeCantHold(
                        $codebase,
                        $to_id,
                        $input_taints,
                    );
                }

                $removed_taints = $removed_taints_by_node[$to_id];
                if ($removed_taints !== 0 && ($path->removed_taints & $removed_taints) !== $removed_taints) {
                    $this->forward_edges[$from_id][$to_id] = $this->getPath(
                        $path->type,
                        $path->length,
                        $path->added_taints & ~$removed_taints,
                        $path->removed_taints | $removed_taints,
                        $path->restored_taints & ~$removed_taints,
                    );
                }
            }
        }
    }

    /**
     * The taints of user input that the element of the property bag the node $node_id is of can't hold, given the type
     * of the array property, if it is the node of such an element (`Class::$name`, `Class::$name inherited`, and their
     * variants per object or call)
     *
     * @psalm-capabilities read-props
     */
    private static function getTaintsPropertyTypeCantHold(Codebase $codebase, string $node_id, int $input_taints): int
    {
        if (preg_match('/^([^ $]+)::\$(\w+)(?: |$)/', $node_id, $matches) !== 1) {
            return 0;
        }

        [, $class_name, $property_name] = $matches;
        if (!$codebase->classlike_storage_provider->has($class_name)) {
            return 0;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class_name);
        if ($class_storage->taint_property_bag === null
            || ReceiverPropertyTaints::isHeldOutsideBag($codebase, $class_storage, $property_name)
        ) {
            return 0;
        }

        $removed_taints = ReceiverPropertyTaints::getElementTaintsToRemove(
            $codebase,
            $class_storage,
            $class_storage->taint_property_bag,
            $property_name,
            $input_taints,
        );

        return $removed_taints | TaintShadows::of($removed_taints);
    }

    /**
     * Records a comparison taking a time that depends on what it compares (see TimingComparisonAnalyzer)
     *
     * @param array{DataFlowNode, array<string, non-empty-list<string>>} $first the sink of the operand, and the types
     *                                                                        of the paths of what flows there
     * @param array{DataFlowNode, array<string, non-empty-list<string>>} $second
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addTimingComparison(array $first, array $second): void
    {
        $this->compared_operands[$first[0]->id] = $second[0]->id;
        $this->compared_operands[$second[0]->id] = $first[0]->id;

        foreach ([$first, $second] as [$operand, $paths]) {
            $this->comparison_operands[$operand->id] = $this->table->encode($operand);
            // the other ones of a comparison analyzed again, as in a loop
            $this->comparison_paths[$operand->id] = $paths + ($this->comparison_paths[$operand->id] ?? []);
        }
    }

    /**
     * Records that $result holds a hash, which must not be compared in a time that depends on it if it is a secret, or
     * else with user input, or if user input was hashed
     *
     * @param DataFlowNode|null $data_sink the sink of what is hashed, null if it isn't known
     * @param array<string, DataFlowNode> $data the nodes of what is hashed
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addHash(
        DataFlowNode $result,
        string $function_id,
        bool $is_secret,
        ?DataFlowNode $data_sink,
        array $data,
    ): void {
        $this->hashes[$result->id] = [
            'function' => $function_id,
            'is_secret' => $is_secret,
            'data' => $data_sink ? [$data_sink->id, $this->table->encode($data_sink), array_keys($data)] : null,
        ];
    }

    /**
     * @psalm-mutation-free
     */
    public function isTimingSink(string $sink_id): bool
    {
        return isset($this->timing_sinks[$sink_id]);
    }

    /**
     * Records that $node holds a stream writing to the response
     *
     * @psalm-external-mutation-free
     */
    public function addOutputStream(DataFlowNode $node): void
    {
        $this->output_streams[$node->id] = true;
    }

    /**
     * Records that $node holds what all the calls share: a flow reaching it in a specialized call leaves the call
     * there (see TaintFlowResolution::walk()), as any other call may read it, then return it.
     *
     * @psalm-external-mutation-free
     */
    public function addSharedState(DataFlowNode $node): void
    {
        $this->shared_state[$node->id] = true;
    }

    /**
     * @psalm-mutation-free
     */
    public function isSharedState(DataFlowNode $node): bool
    {
        return isset($this->shared_state[$node->id]);
    }

    /**
     * Records that the variable whose node $node is was assigned a string starting with $start
     *
     * @psalm-external-mutation-free
     */
    public function addStringStart(DataFlowNode $node, string $start): void
    {
        $this->string_starts[$node->id] = $start;
    }

    /**
     * @param array<string, DataFlowNode> $statements
     * @psalm-capabilities read-props|write-this-props
     */
    public function addDatabaseStatements(DataFlowNode $node, array $statements): void
    {
        $this->database_statements[$node->id] = [...$this->database_statements[$node->id] ?? [], ...$statements];
    }

    /**
     * The prepared statements the nodes hold
     *
     * @param array<string, DataFlowNode> $nodes
     * @return array<string, DataFlowNode>
     * @psalm-mutation-free
     */
    public function getDatabaseStatements(array $nodes): array
    {
        $statements = [];
        foreach ($nodes as $node) {
            $statements += $this->database_statements[$node->id] ?? [];
        }

        return $statements;
    }

    /**
     * @param array{string, list<string>} $url
     * @psalm-capabilities read-props|write-this-props
     */
    public function addUrlHost(DataFlowNode $node, array $url): void
    {
        $this->url_hosts[$node->id] = $url;
    }

    /**
     * The URL the nodes hold the host of: the variable and the ids of the nodes it held, if all of them hold the host
     * of the same
     *
     * @param array<string, DataFlowNode> $nodes
     * @return ?array{string, list<string>}
     * @psalm-mutation-free
     */
    public function getUrlOfHost(array $nodes): ?array
    {
        $url = null;
        foreach ($nodes as $node) {
            $node_url = $this->url_hosts[$node->id] ?? null;
            if ($node_url === null || ($url !== null && $url !== $node_url)) {
                return null;
            }

            $url = $node_url;
        }

        return $url;
    }

    /**
     * @param list<array{string, list<string>, int, 'validator'|'violations'}> $validations
     * @psalm-capabilities read-props|write-this-props
     */
    public function addTaintValidations(DataFlowNode $node, array $validations): void
    {
        $this->taint_validations[$node->id] = [...$this->taint_validations[$node->id] ?? [], ...$validations];
    }

    /**
     * @param array{string, list<string>, int, 'validator'|'violations'} $validation
     * @psalm-capabilities read-props|write-this-props
     */
    public function addTaintValidationOfCall(string $call, array $validation): void
    {
        $this->taint_validations_of_calls[$call][$validation[0]] = $validation;
    }

    /**
     * @return list<array{string, list<string>, int, 'validator'|'violations'}>
     * @psalm-mutation-free
     */
    public function getTaintValidationsOfCall(string $call): array
    {
        return array_values($this->taint_validations_of_calls[$call] ?? []);
    }

    /**
     * The validations all the nodes hold the result of
     *
     * @param array<string, DataFlowNode> $nodes
     * @return list<array{string, list<string>, int, 'validator'|'violations'}>
     * @psalm-mutation-free
     */
    public function getTaintValidations(array $nodes): array
    {
        $validations = null;
        foreach ($nodes as $node) {
            $node_validations = $this->taint_validations[$node->id] ?? [];
            $validations = $validations === null ? $node_validations : ($validations === $node_validations
                ? $validations
                : []);
        }

        return $validations ?? [];
    }

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    public function addCanonicalPath(DataFlowNode $node): void
    {
        $this->canonical_paths[$node->id] = true;
    }

    /**
     * Whether all the nodes hold a canonical path
     *
     * @param array<string, DataFlowNode> $nodes
     * @psalm-mutation-free
     */
    public function areCanonicalPaths(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!isset($this->canonical_paths[$node->id])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Records that the variable whose node $node is was assigned an empty array: its items start with anything
     *
     * @psalm-external-mutation-free
     */
    public function addEmptyArray(DataFlowNode $node): void
    {
        $this->empty_arrays[$node->id] = true;
    }

    /**
     * @psalm-mutation-free
     */
    public function isEmptyArray(string $node_id): bool
    {
        return isset($this->empty_arrays[$node_id]);
    }

    /**
     * Enters a nested taint tracking scope for $file_path so per-scope incoming edges are indexed
     * for O(local) nested taint queries and freed once top-level file analysis completes.
     *
     * @psalm-external-mutation-free
     */
    public function beginNestedTaintTracking(
        string $file_path,
        bool $retain = false,
        ?string $body_suffix = null,
    ): void {
        if ($this->nested_taint_tracking_depth === 0 && $this->forward_edges === []) {
            $this->nested_taint_incoming_complete = true;
        }

        if ($body_suffix !== null) {
            $this->nested_taint_body_suffix_stack[] = $this->nested_taint_body_suffix;
            $this->nested_taint_body_suffix = $body_suffix;
        }

        $scope_key = $this->getNestedTaintScopeKey($file_path);

        if (isset($this->cleared_nested_taint_files[$scope_key])) {
            $was_indexed = $this->cleared_nested_taint_files[$scope_key];
            unset(
                $this->cleared_nested_taint_files[$scope_key],
                $this->preserved_nested_taint_nodes[$scope_key],
            );
            $this->unindexed_nested_taint_files[$scope_key] = true;
            if ($was_indexed) {
                $this->reentered_indexed_nested_taint_files[$scope_key] = true;
                if (isset($this->preserved_nested_taint_leaves[$scope_key])) {
                    foreach ($this->preserved_nested_taint_leaves[$scope_key] as $leaf_id => $_) {
                        if (!isset($this->sources[$leaf_id])
                            && !isset($this->invalidated_nested_taint_nodes[$scope_key][$leaf_id])
                            && !isset($this->disqualified_nested_taint_leaves[$scope_key][$leaf_id])
                        ) {
                            $this->nested_taint_nodes[$scope_key][$leaf_id] = true;
                        }
                    }
                }
            }
            unset($this->preserved_nested_taint_leaves[$scope_key]);

            if ($this->nested_taint_body_suffix === null) {
                $this->retained_nested_taint_files[$scope_key] = true;
            }
        }

        $this->nested_taint_tracking_depth++;
        $this->active_nested_taint_files[$scope_key] = ($this->active_nested_taint_files[$scope_key] ?? 0) + 1;

        if ($retain && $this->nested_taint_body_suffix === null) {
            $this->retained_nested_taint_files[$scope_key] = true;
        }
    }

    /**
     * Exits a nested taint tracking scope for $file_path, releasing per-scope nested taint tracking
     * state for non-retained scopes once the enclosing top-level file finishes.
     *
     * @psalm-external-mutation-free
     */
    public function endNestedTaintTracking(
        string $file_path,
        bool $retain,
        bool $is_included,
        ?string $body_suffix = null,
        bool $may_be_reincluded = false,
    ): void {
        $scope_key = $this->getNestedTaintScopeKey($file_path);
        $effective_retain = $retain && $this->nested_taint_body_suffix === null;

        // Preserve verified cross-scope nested taint nodes while all scopes are still active and indexed
        if ($this->nested_taint_tracking_depth === 1) {
            if (!$effective_retain
                && $body_suffix === null
                && !isset($this->retained_nested_taint_files[$scope_key])
                && ($this->active_nested_taint_files[$scope_key] ?? 0) <= 1
            ) {
                $this->preserveCrossScopeNestedTaintNodes($scope_key);
            }

            if ($body_suffix === null) {
                foreach ($this->pending_cleared_nested_taint_files as $pending_scope => $_) {
                    if (!isset($this->retained_nested_taint_files[$pending_scope])
                        && !str_contains($pending_scope, "\0")
                    ) {
                        $this->preserveCrossScopeNestedTaintNodes($pending_scope);
                    }
                }
            }
        }

        if ($this->nested_taint_tracking_depth > 0) {
            $this->nested_taint_tracking_depth--;
        }

        if (isset($this->active_nested_taint_files[$scope_key])) {
            if ($this->active_nested_taint_files[$scope_key] <= 1) {
                unset($this->active_nested_taint_files[$scope_key]);
            } else {
                $this->active_nested_taint_files[$scope_key]--;
            }
        }

        if ($body_suffix !== null) {
            $this->nested_taint_body_suffix = array_pop($this->nested_taint_body_suffix_stack);
        }

        if ($effective_retain) {
            $this->retained_nested_taint_files[$scope_key] = true;
        } elseif (!isset($this->retained_nested_taint_files[$scope_key])
            && !isset($this->active_nested_taint_files[$scope_key])
        ) {
            if ($body_suffix !== null) {
                $this->clearNestedTaintFile($scope_key, false);
            } elseif ($is_included || $this->nested_taint_tracking_depth > 0) {
                $this->pending_cleared_nested_taint_files[$scope_key]
                    = ($this->pending_cleared_nested_taint_files[$scope_key] ?? false) || $may_be_reincluded;
            } else {
                $this->clearNestedTaintFile($scope_key, true, $may_be_reincluded);
            }
        }

        if ($this->nested_taint_tracking_depth === 0 && $this->pending_cleared_nested_taint_files !== []) {
            foreach ($this->pending_cleared_nested_taint_files as $pending_scope => $pending_may_reinclude) {
                if (!isset($this->retained_nested_taint_files[$pending_scope])) {
                    $this->clearNestedTaintFile($pending_scope, true, $pending_may_reinclude);
                }
            }

            $this->pending_cleared_nested_taint_files = [];
        }
    }

    /**
     * Marks that subsequent addPath() calls targeting $node are genuine ArrayAnalyzer leaf
     * creation edges until endNestedTaintLeafCreation() is called.
     *
     * @psalm-external-mutation-free
     */
    public function beginNestedTaintLeafCreation(DataFlowNode $node): void
    {
        $this->creating_nested_taint_leaf_id = $node->id;
    }

    /**
     * Ends a beginNestedTaintLeafCreation() scope.
     *
     * @psalm-external-mutation-free
     */
    public function endNestedTaintLeafCreation(): void
    {
        $this->creating_nested_taint_leaf_id = null;
    }

    /**
     * @psalm-mutation-free
     */
    private function getNestedTaintScopeKey(string $file_path): string
    {
        return $this->nested_taint_body_suffix !== null
            ? $file_path . "\0" . $this->nested_taint_body_suffix
            : $file_path;
    }

    /**
     * Evaluates cross-scope propagation candidates belonging to $scope_key before it is cleared.
     *
     * @psalm-external-mutation-free
     */
    private function preserveCrossScopeNestedTaintNodes(string $scope_key): void
    {
        if (!isset($this->cross_scope_nested_taint_candidates[$scope_key])) {
            return;
        }

        $candidates = $this->cross_scope_nested_taint_candidates[$scope_key];
        unset($this->cross_scope_nested_taint_candidates[$scope_key]);

        foreach ($candidates as $node_id => $_) {
            if ($this->isNestedTaintNodeInScope($node_id, $scope_key)) {
                $this->preserved_nested_taint_nodes[$scope_key][$node_id] = true;
            }
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function invalidatePreservedNestedTaintScope(string $scope_key, string $node_id): void
    {
        unset(
            $this->preserved_nested_taint_nodes[$scope_key],
            $this->preserved_nested_taint_leaves[$scope_key][$node_id],
        );

        if (($this->preserved_nested_taint_leaves[$scope_key] ?? null) === []) {
            unset($this->preserved_nested_taint_leaves[$scope_key]);
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function clearNestedTaintFile(
        string $scope_key,
        bool $mark_cleared,
        bool $preserve_leaves = false,
    ): void {
        $was_leaf_indexed = $this->nested_taint_incoming_complete
            && (!isset($this->unindexed_nested_taint_files[$scope_key])
                || isset($this->reentered_indexed_nested_taint_files[$scope_key]));

        if ($mark_cleared
            && $preserve_leaves
            && $was_leaf_indexed
            && isset($this->nested_taint_nodes[$scope_key])
        ) {
            foreach ($this->nested_taint_nodes[$scope_key] as $leaf_id => $_) {
                if (!isset($this->sources[$leaf_id])
                    && !isset($this->invalidated_nested_taint_nodes[$scope_key][$leaf_id])
                    && !isset($this->disqualified_nested_taint_leaves[$scope_key][$leaf_id])
                ) {
                    $this->preserved_nested_taint_leaves[$scope_key][$leaf_id] = true;
                }
            }
        }

        unset(
            $this->nested_taint_nodes[$scope_key],
            $this->nested_taint_incoming[$scope_key],
            $this->nested_taint_leaf_creation_edges[$scope_key],
            $this->unindexed_nested_taint_files[$scope_key],
            $this->reentered_indexed_nested_taint_files[$scope_key],
            $this->cross_scope_nested_taint_candidates[$scope_key],
        );

        if ($mark_cleared) {
            $this->cleared_nested_taint_files[$scope_key] = $was_leaf_indexed;
        } else {
            unset(
                $this->invalidated_nested_taint_nodes[$scope_key],
                $this->disqualified_nested_taint_leaves[$scope_key],
                $this->preserved_nested_taint_nodes[$scope_key],
                $this->preserved_nested_taint_leaves[$scope_key],
            );
        }
    }

    /**
     * Releases all transient nested-taint tracking state once analysis finishes and taint graph
     * resolution begins.
     *
     * @psalm-external-mutation-free
     */
    private function clearNestedTaintTrackingState(): void
    {
        $this->nested_taint_nodes = [];
        $this->invalidated_nested_taint_nodes = [];
        $this->nested_taint_incoming = [];
        $this->nested_taint_leaf_creation_edges = [];
        $this->active_nested_taint_files = [];
        $this->retained_nested_taint_files = [];
        $this->cleared_nested_taint_files = [];
        $this->disqualified_nested_taint_leaves = [];
        $this->reentered_indexed_nested_taint_files = [];
        $this->cross_scope_nested_taint_candidates = [];
        $this->preserved_nested_taint_nodes = [];
        $this->preserved_nested_taint_leaves = [];
        $this->pending_cleared_nested_taint_files = [];
        $this->unindexed_nested_taint_files = [];
        $this->nested_taint_tracking_depth = 0;
        $this->nested_taint_incoming_complete = false;
        $this->creating_nested_taint_leaf_id = null;
        $this->nested_taint_body_suffix = null;
        $this->nested_taint_body_suffix_stack = [];
    }

    /**
     * @psalm-external-mutation-free
     */
    private function removeNestedTaintNode(string $scope_key, string $node_id): void
    {
        if (!isset($this->nested_taint_nodes[$scope_key][$node_id])) {
            return;
        }

        unset($this->nested_taint_nodes[$scope_key][$node_id]);

        if ($this->nested_taint_nodes[$scope_key] === []) {
            unset($this->nested_taint_nodes[$scope_key]);
        }
    }

    /**
     * @psalm-mutation-free
     */
    private function isNestedTaintFileTracked(string $scope_key): bool
    {
        if (isset($this->cleared_nested_taint_files[$scope_key])) {
            return false;
        }

        if ($this->nested_taint_tracking_depth === 0) {
            return true;
        }

        return isset($this->active_nested_taint_files[$scope_key])
            || isset($this->pending_cleared_nested_taint_files[$scope_key])
            || isset($this->retained_nested_taint_files[$scope_key]);
    }

    /**
     * Records that outer array node $node only carries taint already represented by the nested
     * parent nodes on the array's keys/values.
     *
     * @psalm-external-mutation-free
     */
    public function markNestedTaintNode(DataFlowNode $node): void
    {
        $file_path = $node->code_location?->file_path;
        if ($file_path === null || !DataFlowNode::isLocalAssignmentId($node->id)) {
            return;
        }

        $scope_key = $this->getNestedTaintScopeKey($file_path);
        if (!$this->isNestedTaintFileTracked($scope_key)
            || isset($this->sources[$node->id])
            || isset($this->invalidated_nested_taint_nodes[$scope_key][$node->id])
        ) {
            return;
        }

        if ($this->hasDisqualifyingLeafIncomingEdge($node->id, $scope_key)) {
            $this->removeNestedTaintNode($scope_key, $node->id);
            $this->invalidated_nested_taint_nodes[$scope_key][$node->id] = true;

            return;
        }

        $this->nested_taint_nodes[$scope_key][$node->id] = true;
    }

    /**
     * Explicitly invalidates nested-only tracking for $node (e.g. when a later loop pass widens
     * an array node or a by-ref fetch/assignment writes back into it so its taint can no longer
     * be represented solely by nested parent nodes).
     *
     * @psalm-external-mutation-free
     */
    public function unmarkNestedTaintNode(DataFlowNode $node): void
    {
        $file_path = $node->code_location?->file_path;
        if ($file_path === null || !DataFlowNode::isLocalAssignmentId($node->id)) {
            return;
        }

        $scope_key = $this->getNestedTaintScopeKey($file_path);
        $had_nested_tracking = $this->nested_taint_tracking_depth > 0 || $this->nested_taint_nodes !== [];
        $this->invalidatePreservedNestedTaintScope($scope_key, $node->id);
        $this->removeNestedTaintNode($scope_key, $node->id);

        if ($had_nested_tracking || isset($this->cleared_nested_taint_files[$scope_key])) {
            $this->invalidated_nested_taint_nodes[$scope_key][$node->id] = true;
        }

        if ($scope_key !== $file_path) {
            $this->invalidatePreservedNestedTaintScope($file_path, $node->id);
            $this->removeNestedTaintNode($file_path, $node->id);
            if ($had_nested_tracking || isset($this->cleared_nested_taint_files[$file_path])) {
                $this->invalidated_nested_taint_nodes[$file_path][$node->id] = true;
            }
        }
    }

    /**
     * Whether outer array node $node_id only carries taint represented by nested parent nodes
     * (either created directly by ArrayAnalyzer or reached solely via plain '=' or
     * 'arrayvalue-overwrite-*' assignments from such nodes).
     *
     * @psalm-external-mutation-free
     */
    public function isNestedTaintNode(string $node_id): bool
    {
        return $this->isNestedTaintNodeInScope($node_id, null);
    }

    /**
     * Evaluates whether $node_id is a nested-only taint node. When $restrict_to_scope is non-null,
     * the proof must remain strictly within that single tracked scope and never rely on
     * cross-scope predecessors or previously preserved scopes.
     *
     * @psalm-external-mutation-free
     */
    private function isNestedTaintNodeInScope(string $node_id, ?string $restrict_to_scope = null): bool
    {
        if (isset($this->sources[$node_id]) || !DataFlowNode::isLocalAssignmentId($node_id)) {
            return false;
        }

        if ($restrict_to_scope !== null) {
            if (!isset($this->nested_taint_nodes[$restrict_to_scope])
                || !$this->isNestedTaintFileTracked($restrict_to_scope)
            ) {
                return false;
            }
        } elseif ($this->nested_taint_nodes === [] && $this->preserved_nested_taint_nodes === []) {
            return false;
        }

        $initial_state = $this->resolveNestedTaintNodeState($node_id, $restrict_to_scope);
        if ($initial_state === true) {
            return true;
        }
        if ($initial_state === null) {
            return false;
        }

        $stack = [$node_id];
        /** @var array<string, true> $visited */
        $visited = [];
        $reached_leaf = false;

        while ($stack !== []) {
            $current_id = array_pop($stack);

            if (isset($visited[$current_id])) {
                continue;
            }

            $visited[$current_id] = true;

            if ($current_id === $node_id) {
                $current_state = $initial_state;
            } else {
                if (isset($this->sources[$current_id]) || !DataFlowNode::isLocalAssignmentId($current_id)) {
                    return false;
                }

                $current_state = $this->resolveNestedTaintNodeState($current_id, $restrict_to_scope);
                if ($current_state === true) {
                    $reached_leaf = true;
                    continue;
                }
                if ($current_state === null) {
                    return false;
                }
            }

            $has_propagation_pred = false;
            foreach ($this->getNestedTaintIncomingEdges($current_state, $current_id) as $from_id => $path) {
                $classification = self::classifyNestedTaintIncomingEdge($from_id, $current_id, $path);
                if ($classification === 'reject') {
                    return false;
                }

                if ($classification === 'propagate') {
                    $has_propagation_pred = true;
                    if (!isset($visited[$from_id])) {
                        $stack[] = $from_id;
                    }
                }
            }

            if (!$has_propagation_pred) {
                return false;
            }
        }

        return $reached_leaf;
    }

    /**
     * Resolves a local assignment node's nested-taint status: true if it is a valid leaf or
     * preserved node, null if rejected, or the tracked scope key to inspect incoming edges in.
     *
     * @return string|true|null
     * @psalm-mutation-free
     */
    private function resolveNestedTaintNodeState(string $node_id, ?string $restrict_to_scope): string|bool|null
    {
        $row = $this->nodes[$node_id] ?? null;
        $file_path = $row !== null ? $this->table->getFilePath($row) : null;

        if ($file_path === null) {
            if ($row === null) {
                if ($restrict_to_scope !== null) {
                    return isset($this->nested_taint_nodes[$restrict_to_scope][$node_id])
                        && !isset($this->invalidated_nested_taint_nodes[$restrict_to_scope][$node_id])
                        ? true
                        : null;
                }

                return $this->isMarkedNestedTaintLeaf($node_id) ? true : null;
            }

            return null;
        }

        $scope_key = $this->getNestedTaintScopeKey($file_path);
        if ($restrict_to_scope !== null && $scope_key !== $restrict_to_scope) {
            return null;
        }

        if (isset($this->invalidated_nested_taint_nodes[$scope_key][$node_id])) {
            return null;
        }

        if (!$this->isNestedTaintFileTracked($scope_key)) {
            return $restrict_to_scope === null && isset($this->preserved_nested_taint_nodes[$scope_key][$node_id])
                ? true
                : null;
        }

        if (isset($this->nested_taint_nodes[$scope_key][$node_id])) {
            return true;
        }

        return $scope_key;
    }

    /**
     * Lazily rebuilds the per-scope incoming index once for an unindexed active scope so repeated
     * queries and DFS hops stay O(local) instead of rescanning $forward_edges.
     *
     * @psalm-external-mutation-free
     */
    private function ensureNestedTaintIncomingIndexed(string $scope_key): void
    {
        if (!isset($this->unindexed_nested_taint_files[$scope_key])) {
            return;
        }

        $nul_pos = strpos($scope_key, "\0");
        $scope_file = $nul_pos !== false ? substr($scope_key, 0, $nul_pos) : $scope_key;
        $scope_suffix = $nul_pos !== false ? substr($scope_key, $nul_pos + 1) : null;
        $skip_reentered_leaves = isset($this->reentered_indexed_nested_taint_files[$scope_key]);

        foreach ($this->forward_edges as $from_id => $targets) {
            foreach ($targets as $to_id => $_) {
                if ($from_id === $to_id
                    || ($skip_reentered_leaves && self::isArrayLiteralLeafNodeId($to_id))
                    || ($scope_suffix !== null && !str_ends_with($to_id, $scope_suffix))
                    || !DataFlowNode::isLocalAssignmentId($to_id)
                ) {
                    continue;
                }

                $to_row = $this->nodes[$to_id] ?? null;
                if ($to_row !== null && $this->table->getFilePath($to_row) === $scope_file) {
                    $this->nested_taint_incoming[$scope_key][$to_id][$from_id] = true;

                    if (!$skip_reentered_leaves
                        && self::isArrayLiteralLeafNodeId($to_id)
                        && !isset($this->nested_taint_leaf_creation_edges[$scope_key][$to_id][$from_id])
                    ) {
                        $this->disqualified_nested_taint_leaves[$scope_key][$to_id] = true;
                    }
                }
            }
        }

        unset(
            $this->unindexed_nested_taint_files[$scope_key],
            $this->reentered_indexed_nested_taint_files[$scope_key],
        );
    }

    /**
     * @return array<string, Path>
     * @psalm-external-mutation-free
     */
    private function getNestedTaintIncomingEdges(string $scope_key, string $node_id): array
    {
        $edges = [];

        if ($this->nested_taint_tracking_depth > 0 && $this->nested_taint_incoming_complete) {
            if (isset($this->unindexed_nested_taint_files[$scope_key])) {
                $this->ensureNestedTaintIncomingIndexed($scope_key);
            }

            foreach ($this->nested_taint_incoming[$scope_key][$node_id] ?? [] as $from_id => $_) {
                $path = $this->forward_edges[$from_id][$node_id] ?? null;
                if ($path !== null) {
                    $edges[$from_id] = $path;
                }
            }

            return $edges;
        }

        foreach ($this->forward_edges as $from_id => $targets) {
            $path = $targets[$node_id] ?? null;
            if ($path !== null) {
                $edges[$from_id] = $path;
            }
        }

        return $edges;
    }

    /**
     * @return 'skip'|'reject'|'propagate'
     * @psalm-pure
     */
    private static function classifyNestedTaintIncomingEdge(string $from_id, string $current_id, Path $path): string
    {
        if ($path->added_taints !== 0 || $path->restored_taints !== 0) {
            return 'reject';
        }

        if (self::isLiteralKeyArrayValueAssignmentPathType($path->type)) {
            return 'skip';
        }

        if (self::isNestedTaintPropagationPathType($path->type)) {
            return $from_id !== $current_id ? 'propagate' : 'skip';
        }

        return 'reject';
    }

    /**
     * @psalm-mutation-free
     */
    private function isMarkedNestedTaintLeaf(string $node_id): bool
    {
        foreach ($this->nested_taint_nodes as $scope_key => $scope_nodes) {
            if (isset($scope_nodes[$node_id])
                && $this->isNestedTaintFileTracked($scope_key)
                && !isset($this->invalidated_nested_taint_nodes[$scope_key][$node_id])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks whether $node_id already has an incoming edge that was not recorded as a clean
     * ArrayAnalyzer leaf creation edge inside beginNestedTaintLeafCreation().
     *
     * @psalm-external-mutation-free
     */
    private function hasDisqualifyingLeafIncomingEdge(string $node_id, string $scope_key): bool
    {
        if (isset($this->disqualified_nested_taint_leaves[$scope_key][$node_id])) {
            return true;
        }

        $creation_edges = $this->nested_taint_leaf_creation_edges[$scope_key][$node_id] ?? [];

        if ($this->nested_taint_tracking_depth > 0 && $this->nested_taint_incoming_complete) {
            if (isset($this->unindexed_nested_taint_files[$scope_key])
                && !(isset($this->reentered_indexed_nested_taint_files[$scope_key])
                    && self::isArrayLiteralLeafNodeId($node_id))
            ) {
                $this->ensureNestedTaintIncomingIndexed($scope_key);

                if (isset($this->disqualified_nested_taint_leaves[$scope_key][$node_id])) {
                    return true;
                }
            }

            foreach ($this->nested_taint_incoming[$scope_key][$node_id] ?? [] as $from_id => $_) {
                $path = $this->forward_edges[$from_id][$node_id] ?? null;
                if ($path !== null
                    && self::isDisqualifyingLeafIncomingEdge($from_id, $path, $creation_edges)
                ) {
                    return true;
                }
            }

            return false;
        }

        foreach ($this->forward_edges as $from_id => $targets) {
            $path = $targets[$node_id] ?? null;
            if ($path !== null && self::isDisqualifyingLeafIncomingEdge($from_id, $path, $creation_edges)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $creation_edges
     * @psalm-pure
     */
    private static function isDisqualifyingLeafIncomingEdge(
        string $from_id,
        Path $path,
        array $creation_edges,
    ): bool {
        return $path->added_taints !== 0
            || $path->restored_taints !== 0
            || !isset($creation_edges[$from_id]);
    }

    /**
     * Whether $node_id is an array-literal leaf node created by ArrayAnalyzer
     * ('array from ...' or 'array[...] from ...'), excluding path-variant and intermediate nodes.
     *
     * @psalm-pure
     */
    private static function isArrayLiteralLeafNodeId(string $node_id): bool
    {
        return !str_contains($node_id, ' via ')
            && (str_starts_with($node_id, 'array from ')
                || (str_starts_with($node_id, 'array[') && str_contains($node_id, '] from ')));
    }

    /**
     * @psalm-pure
     */
    private static function isNestedTaintPropagationPathType(string $path_type): bool
    {
        return $path_type === '=' || str_starts_with($path_type, 'arrayvalue-overwrite-');
    }

    /**
     * @psalm-pure
     */
    private static function isLiteralKeyArrayValueAssignmentPathType(string $path_type): bool
    {
        return strlen($path_type) > 23
            && str_starts_with($path_type, "arrayvalue-assignment-'")
            && str_ends_with($path_type, "'");
    }

    /**
     * @param array<string, DataFlowNode> $nodes
     * @psalm-external-mutation-free
     */
    public function allNestedTaintNodes(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!$this->isNestedTaintNode($node->id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Records that the virtual calls would dispatch nothing through $node: no override may run instead of the method
     *
     * @psalm-external-mutation-free
     */
    public function addEmptyDispatch(DataFlowNode $node): void
    {
        $this->empty_dispatches[$node->id] = true;
    }

    /**
     * @psalm-mutation-free
     */
    public function isEmptyDispatch(DataFlowNode $node): bool
    {
        return isset($this->empty_dispatches[$node->id]);
    }

    /**
     * Records the overrides specialized by call that the virtual calls dispatching through $node go to with nodes of
     * their own (see $call_specialized_dispatches)
     *
     * @param list<CallSpecializedOverride> $overrides
     * @psalm-external-mutation-free
     */
    public function addCallSpecializedDispatch(DataFlowNode $node, array $overrides): void
    {
        $this->call_specialized_dispatches[$node->id] = $overrides;
    }

    /**
     * The overrides specialized by call that the virtual calls dispatching through $node go to with nodes of their own,
     * or null if they weren't looked for yet (see $call_specialized_dispatches)
     *
     * @return list<CallSpecializedOverride>|null
     * @psalm-mutation-free
     */
    public function getCallSpecializedDispatch(DataFlowNode $node): ?array
    {
        return $this->call_specialized_dispatches[$node->id] ?? null;
    }

    /**
     * Records the node of a stream that holds what is written to it
     *
     * @psalm-external-mutation-free
     */
    public function addMemoryStream(DataFlowNode $node): void
    {
        $this->memory_streams[$node->code_location->file_path ?? ''][] = $node->id;
    }

    /**
     * Whether a node is of such a stream, opened in the same file: what the variables and properties it is assigned
     * to hold
     *
     * @psalm-mutation-free
     */
    public function isOfAMemoryStream(DataFlowNode $node): bool
    {
        $ids = $this->memory_streams[$node->code_location->file_path ?? ''] ?? [];
        $seen = [];

        while ($ids !== []) {
            $id = array_pop($ids);

            if ($id === $node->id) {
                return true;
            }

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;

            foreach ($this->forward_edges[$id] ?? [] as $to_id => $path) {
                if ($path->type === '=' || str_starts_with($path->type, 'property-')) {
                    $ids[] = $to_id;
                }
            }
        }

        return false;
    }

    /**
     * Forgets what the analysis recorded of the start of the string assigned to the variable whose node $node is
     *
     * @psalm-external-mutation-free
     */
    public function removeStringStart(DataFlowNode $node): void
    {
        unset($this->string_starts[$node->id]);
    }

    /**
     * The start of the string assigned to the variable whose node has the id, null if the analysis doesn't know it
     *
     * @psalm-mutation-free
     */
    public function getStringStart(string $node_id): ?string
    {
        return $this->string_starts[$node_id] ?? null;
    }

    /**
     * Whether a value of $type may be a stream writing to the response
     *
     * @psalm-mutation-free
     */
    public function isOutputStream(Union $type): bool
    {
        foreach ($type->parent_nodes as $parent_node_id => $_) {
            if (isset($this->output_streams[$parent_node_id])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Makes the values of the array given to a parameter a sink, but not its keys (see
     * FunctionLikeParameter::$value_sinks): the parameter's node flows into the sink through a fetch of any
     * value, so what the array holds only as a key doesn't reach it.
     */
    public function addArgumentValuesSink(
        DataFlowNode $param_node,
        int $taints,
        int $added_taints = 0,
        int $removed_taints = 0,
    ): void {
        $sink = DataFlowNode::getForArgumentValues($param_node, $taints);
        $this->addNode($param_node);
        $this->addNode($sink);
        $this->addSink($sink);
        $this->addPath($param_node, $sink, 'arrayvalue-fetch', $added_taints, $removed_taints);
    }

    /**
     * Makes the values under the literal keys of $key_sinks of the array given to a parameter sinks of their taints
     * (see FunctionLikeParameter::$key_sinks): the parameter's node flows into each sink through a fetch of its key,
     * which a value assigned under another known key doesn't take, while one under a key not known does.
     *
     * @param array<array-key, int> $key_sinks
     */
    public function addArgumentKeySinks(
        DataFlowNode $param_node,
        array $key_sinks,
        int $added_taints = 0,
        int $removed_taints = 0,
    ): void {
        if ($key_sinks === []) {
            return;
        }

        $this->addNode($param_node);

        foreach ($key_sinks as $key => $taints) {
            $sink = DataFlowNode::getForArgumentKey($param_node, (string) $key, $taints);
            $this->addNode($sink);
            $this->addSink($sink);
            $this->addPath($param_node, $sink, "arrayvalue-fetch-'" . $key . "'", $added_taints, $removed_taints);
        }
    }

    /**
     * The graph of a forked worker goes back to the main process serialized: hundreds of thousands of nodes and
     * paths on a large code base. Each id is written once, in a list of them, and the nodes, sources, sinks and
     * paths refer to it by its index there, so that after unserialize() the keys of all those arrays share one
     * string per id. The rows of the nodes (see NodeTable) go as they are, with the table of their strings. The
     * paths go as a string of integers: for each node with paths from it, its index, the number of its paths, and
     * for each, the index of the node it goes to and that of its Path in a list of the distinct ones. A source or
     * sink with the row of the node of its id is written as null.
     *
     * @return array<string, mixed>
     * @psalm-capabilities read-props
     */
    public function __serialize(): array
    {
        $data = get_object_vars($this);
        unset(
            $data['table'],
            $data['nodes'],
            $data['sources'],
            $data['sinks'],
            $data['forward_edges'],
            $data['call_specialized_dispatches'],
            $data['memory_streams'],
            $data['keep_edges'],
            $data['nested_taint_nodes'],
            $data['invalidated_nested_taint_nodes'],
            $data['nested_taint_incoming'],
            $data['nested_taint_leaf_creation_edges'],
            $data['active_nested_taint_files'],
            $data['retained_nested_taint_files'],
            $data['cleared_nested_taint_files'],
            $data['disqualified_nested_taint_leaves'],
            $data['reentered_indexed_nested_taint_files'],
            $data['cross_scope_nested_taint_candidates'],
            $data['preserved_nested_taint_nodes'],
            $data['preserved_nested_taint_leaves'],
            $data['pending_cleared_nested_taint_files'],
            $data['unindexed_nested_taint_files'],
            $data['nested_taint_tracking_depth'],
            $data['nested_taint_incoming_complete'],
            $data['creating_nested_taint_leaf_id'],
            $data['nested_taint_body_suffix'],
            $data['nested_taint_body_suffix_stack'],
        );

        $ids = [];
        $node_rows = [];

        foreach ($this->nodes as $id => $row) {
            $ids[] = $id;
            $node_rows[] = $row;
        }

        /** @var array<string, int> $indexes */
        $indexes = array_flip($ids);

        $data['sources'] = $this->serializeRows($this->sources, $ids, $indexes);
        $data['sinks'] = $this->serializeRows($this->sinks, $ids, $indexes);
        $data['nodes'] = $node_rows;
        unset($node_rows);

        $paths = [];
        $path_indexes = [];
        $edges = [];
        $ints = [];

        foreach ($this->forward_edges as $from_id => $destinations) {
            $ints[] = $indexes[$from_id] ??= self::addId($ids, $from_id);
            $ints[] = count($destinations);

            foreach ($destinations as $to_id => $path) {
                $ints[] = $indexes[$to_id] ??= self::addId($ids, $to_id);

                $path_index = $path_indexes[spl_object_id($path)] ?? null;

                if ($path_index === null) {
                    $path_index = count($path_indexes);
                    $path_indexes[spl_object_id($path)] = $path_index;
                    $paths[] = [
                        $path->type,
                        $path->length,
                        $path->added_taints,
                        $path->removed_taints,
                        $path->restored_taints,
                    ];
                }

                $ints[] = $path_index;
            }

            if (count($ints) >= 65_536) {
                $edges[] = pack('V*', ...$ints);
                $ints = [];
            }
        }

        $edges[] = pack('V*', ...$ints);

        $data['ids'] = $ids;
        $data['edges'] = implode('', $edges);
        $data['paths'] = $paths;
        $data['strings'] = $this->table->strings;
        $data['file_paths'] = $this->table->file_paths;
        $data['file_names'] = $this->table->file_names;

        return $data;
    }

    /**
     * @param list<string> $ids
     * @param-out list<string> $ids
     * @psalm-capabilities write-refs
     */
    private static function addId(array &$ids, string $id): int
    {
        $ids[] = $id;

        return count($ids) - 1;
    }

    /**
     * The rows $rows as the string of the indexes of their ids, and the list of the rows, null for those that are
     * the rows of the nodes of their ids
     *
     * @param array<string, string|DataFlowNode> $rows
     * @param list<string> $ids
     * @param array<string, int> $indexes
     * @param-out list<string> $ids
     * @param-out array<string, int> $indexes
     * @return array{string, list<string|DataFlowNode|null>}
     * @psalm-capabilities read-props|write-refs
     */
    private function serializeRows(array $rows, array &$ids, array &$indexes): array
    {
        $id_indexes = [];
        $list = [];

        foreach ($rows as $id => $row) {
            $id_indexes[] = $indexes[$id] ??= self::addId($ids, $id);
            $list[] = ($this->nodes[$id] ?? null) === $row ? null : $row;
        }

        return [pack('V*', ...$id_indexes), $list];
    }

    /**
     * @param array{
     *     ids: list<string>,
     *     nodes: list<string|DataFlowNode>,
     *     sources: array{string, list<string|DataFlowNode|null>},
     *     sinks: array{string, list<string|DataFlowNode|null>},
     *     edges: string,
     *     paths: list<array{string, int, int, int, int}>,
     *     strings: list<string>,
     *     file_paths: list<string>,
     *     file_names: list<string>,
     *     ...<string, mixed>
     * } $data
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function __unserialize(array $data): void
    {
        $this->table = NodeTable::fromLists($data['strings'], $data['file_paths'], $data['file_names']);

        $ids = $data['ids'];

        $nodes = [];
        foreach ($data['nodes'] as $index => $row) {
            $nodes[$ids[$index]] = $row;
        }

        $this->nodes = $nodes;
        $this->sources = self::unserializeRows($data['sources'], $ids, $nodes);
        $this->sinks = self::unserializeRows($data['sinks'], $ids, $nodes);
        unset($nodes);

        $paths = [];
        foreach ($data['paths'] as [$type, $length, $added_taints, $removed_taints, $restored_taints]) {
            $paths[] = $this->getPath($type, $length, $added_taints, $removed_taints, $restored_taints);
        }

        $forward_edges = [];
        /** @var array<int, int> $ints */
        $ints = $data['edges'] === '' ? [] : unpack('V*', $data['edges']);
        $count = count($ints);

        for ($i = 1; $i <= $count;) {
            $from_id = $ids[$ints[$i]];
            $end = $i + 2 + 2 * $ints[$i + 1];
            $destinations = [];

            for ($i += 2; $i < $end; $i += 2) {
                $destinations[$ids[$ints[$i]]] = $paths[$ints[$i + 1]];
            }

            $forward_edges[$from_id] = $destinations;
        }

        $this->forward_edges = $forward_edges;

        unset(
            $data['ids'],
            $data['nodes'],
            $data['sources'],
            $data['sinks'],
            $data['edges'],
            $data['paths'],
            $data['strings'],
            $data['file_paths'],
            $data['file_names'],
        );

        /** @psalm-suppress MixedAssignment */
        foreach ($data as $property => $value) {
            $this->$property = $value;
        }
    }

    /**
     * @param array{string, list<string|DataFlowNode|null>} $serialized
     * @param list<string> $ids
     * @param array<string, string|DataFlowNode> $nodes
     * @return array<string, string|DataFlowNode>
     * @psalm-pure
     */
    private static function unserializeRows(array $serialized, array $ids, array $nodes): array
    {
        [$packed, $list] = $serialized;
        $rows = [];

        if ($packed === '') {
            return $rows;
        }

        /** @var array<int, int> $id_indexes */
        $id_indexes = unpack('V*', $packed);

        foreach ($list as $index => $row) {
            $id = $ids[$id_indexes[$index + 1]];
            $rows[$id] = $row ?? $nodes[$id];
        }

        return $rows;
    }

    /**
     * Adds the rows of another graph missing from $into, as rows of this table (see NodeTable::importTables())
     *
     * @param array<string, string|DataFlowNode> $into
     * @param array<string, string|DataFlowNode> $rows
     * @param list<int> $strings
     * @param list<int> $files
     * @param-out array<string, string|DataFlowNode> $into
     * @psalm-capabilities write-refs
     */
    private static function importRows(array &$into, array $rows, array $strings, array $files): void
    {
        foreach ($rows as $id => $row) {
            if (!isset($into[$id])) {
                $into[$id] = NodeTable::import($row, $strings, $files);
            }
        }
    }

    /**
     * @param list<int>|null $strings null if the tables of the graphs are the same
     * @param list<int>|null $files
     * @psalm-external-mutation-free
     */
    private function addTimingComparisonsOf(self $other, ?array $strings, ?array $files): void
    {
        $import = static fn(string|DataFlowNode $row): string|DataFlowNode
            => $strings === null || $files === null ? $row : NodeTable::import($row, $strings, $files);

        foreach ($other->comparison_operands as $operand => $row) {
            $this->comparison_operands[$operand] ??= $import($row);
        }

        $this->compared_operands += $other->compared_operands;

        foreach ($other->comparison_paths as $operand => $paths) {
            $this->comparison_paths[$operand] ??= [];

            foreach ($paths as $from_id => $types) {
                $this->comparison_paths[$operand][$from_id] ??= $types;
            }
        }

        foreach ($other->hashes as $id => $hash) {
            if (isset($this->hashes[$id])) {
                continue;
            }

            if ($hash['data'] !== null) {
                $hash['data'][1] = $import($hash['data'][1]);
            }

            $this->hashes[$id] = $hash;
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addGraph(self $other): void
    {
        if ($this->table->isEmpty() && $this->nodes === [] && $this->sources === [] && $this->sinks === []) {
            // the rows of the first graph merged are rows of a copy of its table
            $this->table = clone $other->table;
            $this->sources = $other->sources;
            $this->sinks = $other->sinks;
            $this->nodes = $other->nodes;
            $strings = $files = null;
        } else {
            [$strings, $files] = $this->table->importTables($other->table);

            self::importRows($this->sources, $other->sources, $strings, $files);
            self::importRows($this->sinks, $other->sinks, $strings, $files);
            self::importRows($this->nodes, $other->nodes, $strings, $files);
        }

        $this->addTimingComparisonsOf($other, $strings, $files);

        $this->specialized_calls += $other->specialized_calls;
        $this->generator_sent_nodes += $other->generator_sent_nodes;
        $this->shared_state += $other->shared_state;

        foreach ($other->cli_output_sinks as $sink_id => $method_ids) {
            $this->cli_output_sinks[$sink_id] = ($this->cli_output_sinks[$sink_id] ?? []) + $method_ids;
        }

        foreach ($other->cli_output_paths as $from_id => $paths) {
            foreach ($paths as $to_id => $method_ids) {
                $this->cli_output_paths[$from_id][$to_id] = ($this->cli_output_paths[$from_id][$to_id] ?? [])
                    + $method_ids;
            }
        }

        foreach ($other->generator_sends as $key => $map) {
            $this->generator_sends[$key] = ($this->generator_sends[$key] ?? []) + $map;
        }

        foreach ($other->speculative_calls as $key => $map) {
            $this->speculative_calls[$key] = ($this->speculative_calls[$key] ?? []) + $map;
        }

        if ($other->forward_edges !== [] || $other->sources !== []) {
            $this->preserved_nested_taint_nodes = [];
            $this->preserved_nested_taint_leaves = [];
        }

        if ($other->sources !== [] && $this->nested_taint_nodes !== []) {
            foreach ($this->nested_taint_nodes as $scope_key => $file_nodes) {
                foreach ($file_nodes as $node_id => $_) {
                    if (isset($other->sources[$node_id])) {
                        $this->removeNestedTaintNode($scope_key, $node_id);
                    }
                }
            }
        }

        if ($other->forward_edges !== []) {
            if ($this->nested_taint_incoming_complete) {
                $this->nested_taint_incoming_complete = false;
            }

            if ($this->nested_taint_nodes !== []) {
                $merged_targets = [];
                foreach ($other->forward_edges as $targets) {
                    foreach ($targets as $to_id => $_) {
                        $merged_targets[$to_id] = true;
                    }
                }

                foreach ($this->nested_taint_nodes as $scope_key => $file_nodes) {
                    foreach ($file_nodes as $node_id => $_) {
                        if (isset($merged_targets[$node_id])) {
                            $this->removeNestedTaintNode($scope_key, $node_id);
                            $this->invalidated_nested_taint_nodes[$scope_key][$node_id] = true;
                        }
                    }
                }
            }
        }

        foreach ($other->forward_edges as $key => $map) {
            if (!isset($this->forward_edges[$key])) {
                $this->forward_edges[$key] = $map;

                continue;
            }

            $from = $this->nodes[$key] ?? $this->sources[$key] ?? null;

            foreach ($map as $to_id => $path) {
                $this->mergePath($key, $from, $to_id, $path);
            }
        }

        foreach ($other->specializations as $key => $map) {
            if (!isset($this->specializations[$key])) {
                $this->specializations[$key] = $map;
            } else {
                $this->specializations[$key] += $map;
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function getPredecessorPath(DataFlowNode $source): string
    {
        $location_summary = '';

        if ($source->code_location) {
            $location_summary = $source->code_location->getShortSummary();
        }

        $source_descriptor = $source->label . ($location_summary ? ' (' . $location_summary . ')' : '');

        $previous_source = $source->taintSource;

        if ($previous_source) {
            if ($previous_source === $source) {
                return '';
            }

            if ($source->code_location
                && $previous_source->code_location
                && $previous_source->code_location->getHash() === $source->code_location->getHash()
                && $previous_source->taintSource
            ) {
                return $this->getPredecessorPath($previous_source->taintSource) . ' -> ' . $source_descriptor;
            }

            return $this->getPredecessorPath($previous_source) . ' -> ' . $source_descriptor;
        }

        return $source_descriptor;
    }

    /**
     * @psalm-mutation-free
     */
    public function getSuccessorPath(DataFlowNode $sink): string
    {
        $location_summary = '';

        if ($sink->code_location) {
            $location_summary = $sink->code_location->getShortSummary();
        }

        $sink_descriptor = $sink->label . ($location_summary ? ' (' . $location_summary . ')' : '');

        $next_sink = $sink->taintSource;

        if ($next_sink) {
            if ($next_sink === $sink) {
                return '';
            }

            if ($sink->code_location
                && $next_sink->code_location
                && $next_sink->code_location->getHash() === $sink->code_location->getHash()
                && $next_sink->taintSource
            ) {
                return $sink_descriptor . ' -> ' . $this->getSuccessorPath($next_sink->taintSource);
            }

            return $sink_descriptor . ' -> ' . $this->getSuccessorPath($next_sink);
        }

        return $sink_descriptor;
    }

    /**
     * @return list<array{location: ?CodeLocation, label: string, entry_path_type: string}>
     * @psalm-mutation-free
     */
    public function getIssueTrace(DataFlowNode $source): array
    {
        $out = [];
        do {
            /** @var DataFlowNode $source */
            $previous_source = $source->taintSource;
            if ($previous_source === $source) {
                break;
            }
            $path_types = $source->path_types;
            array_unshift($out, [
                'location' => $source->code_location,
                'label' => $source->label,
                'entry_path_type' => end($path_types) ?: '',
            ]);
            $source = $previous_source;
        } while ($previous_source);

        return $out;
    }

    public function connectSinksAndSources(Progress $progress): void
    {
        $this->clearNestedTaintTrackingState();
        $progress->startPhase(Phase::TAINT_GRAPH_RESOLUTION);
        Perf\Collector::step('taint.prepare.sort');

        // the graph is dumped in the same order whichever order the analysis of the files added it in
        ksort($this->forward_edges);
        ksort($this->specializations);

        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();

        Perf\Collector::step('taint.prepare.cli_output');
        $this->removeCliOutputTaints($codebase);

        Perf\Collector::step('taint.prepare.property_types');
        $this->removeTaintsPropertyTypesCantHold($codebase);

        Perf\Collector::step('taint.prepare.despecialize');
        $this->despecializeImpureCalls($codebase);

        if ($this->generator_sends) {
            Perf\Collector::step('taint.prepare.reverse_edges');
            $reverse = $this->getReverseEdges();
            Perf\Collector::step('taint.prepare.generator_sends');
            $this->linkGeneratorSends($reverse);
            unset($reverse);
        }

        $this->connectTimingComparisons($codebase->getInputTaints());

        Perf\Collector::step('taint.prepare.specializations');

        // Remove all specializations without an outgoing edge
        foreach ($this->specializations as $k => &$map) {
            foreach ($map as $kk => $specialized_id) {
                if (!isset($this->forward_edges[$specialized_id])) {
                    unset($map[$kk]);
                }
            }
            if (!$map) {
                unset($this->specializations[$k]);
            }
        } unset($map);

        Perf\Collector::step('taint.resolve');
        Perf\Collector::taint(
            count($this->nodes),
            count($this->sources),
            count($this->sinks),
            count($this->specializations),
        );

        $resolution = new TaintFlowResolution(
            $this,
            $this->forward_edges,
            $this->nodes,
            $this->sources,
            $this->sinks,
            $this->specializations,
            $this->specialized_calls,
            $this->despecialized_calls,
            $this->impure_functions,
            $this->shared_state,
            $this->table,
            Config::getInstance(),
            $project_analyzer,
            $codebase,
        );

        // the resolution changes its own copy of the edges: kept here too, both would stay in memory for the whole
        // resolution
        if (!$this->keep_edges) {
            $this->forward_edges = [];
        }

        $this->sinks = [];
        $this->sources = [];

        // PHP keeps a page of small values assigned to their size even once all of them are freed. The analysis and
        // the preparation above leave up to a few hundred MB of such pages, in sizes the walk hardly uses: handed back,
        // the walk, where the run peaks, reuses them rather than taking new memory
        gc_mem_caches();

        $resolution->resolve($progress);

        $this->reportTimingComparisons();

        $progress->taskDone(0);
    }

    /**
     * Finds the secrets that reach the comparisons (see addTimingComparison()) directly, and adds the sinks of their
     * operands, only where they may be reached, as the resolution replays a sink inside a function-like for each of its
     * calls: for secrets and user input where a secret may reach one of them, and for user input where a plain hash
     * reaches the other, or is one of it.
     *
     * Removes the paths only secrets take, such as those of hashes, where no secret can reach: a path from a node
     * keeps its specializations (see connectSinksAndSources()), which changes how flows of user input leave them.
     */
    private function connectTimingComparisons(int $input_taints): void
    {
        Perf\Collector::step('taint.prepare.secrets_reach');
        $reached = $this->getNodesSecretsMayReach();

        // in the same order whichever order the analysis of the files added them in
        ksort($this->comparison_paths);
        ksort($this->hashes);

        $operands_of_nodes = [];
        $operand_taints = [];

        /** @var array<string, list<array{string, string}>> $timing_sinks */
        $timing_sinks = [];

        foreach ($this->comparison_paths as $operand => $paths) {
            foreach ($paths as $from_id => $_) {
                $operands_of_nodes[$from_id][] = $operand;

                if (isset($reached[$from_id])) {
                    $comparison = $this->getComparison($operand);

                    foreach ([$operand, $this->compared_operands[$operand]] as $sink_id) {
                        if (!isset($operand_taints[$sink_id])) {
                            $operand_taints[$sink_id] = self::COMPARED_SECRETS | $input_taints;
                            $timing_sinks[$sink_id][] = [$comparison, $sink_id];
                        }
                    }
                }
            }
        }

        Perf\Collector::step('taint.prepare.follow_secrets');
        $compared_hashes = $operands_of_nodes === [] ? [] : $this->followSecrets($operands_of_nodes);

        Perf\Collector::step('taint.prepare.incoming_paths');
        $incoming = $compared_hashes !== [] && $this->hasETags() ? $this->getIncomingPaths() : null;

        // the paths only secrets take were followed above
        Perf\Collector::step('taint.prepare.secret_paths');
        $this->removePathsOfSecrets($reached);
        Perf\Collector::step('taint.prepare.timing_sinks');

        foreach ($compared_hashes as [$operand, $hash]) {
            $comparison = $this->getComparison($operand);
            $compared_operand = $this->compared_operands[$operand];
            $kind = 'hash ' . $hash['function'];

            $compared_ids = array_keys($this->comparison_paths[$compared_operand]);

            if ($incoming !== null && $this->isETag($compared_ids, $incoming)) {
                continue;
            }

            if ($compared_ids !== []) {
                $operand_taints[$compared_operand] = ($operand_taints[$compared_operand] ?? 0) | $input_taints;
                $timing_sinks[$compared_operand][] = [$comparison, $kind];
            }

            if ($hash['data'] !== null) {
                [$sink_id, $row, $from_ids] = $hash['data'];

                if (!isset($timing_sinks[$sink_id])) {
                    $sink = $this->table->decode($sink_id, $row)->setTaints($input_taints);
                    $this->addSink($sink);

                    foreach ($from_ids as $from_id) {
                        $this->addPathToSink($from_id, $sink, 'arg');
                    }
                }

                $timing_sinks[$sink_id][] = [$comparison, $kind];
            }
        }

        unset($incoming);

        foreach ($operand_taints as $operand => $taints) {
            $sink = $this->table->decode($operand, $this->comparison_operands[$operand])->setTaints($taints);
            $this->addSink($sink);

            foreach ($this->comparison_paths[$operand] as $from_id => $types) {
                foreach ($types as $type) {
                    $this->addPathToSink($from_id, $sink, $type);
                }
            }
        }

        $this->timing_sinks = $timing_sinks;
        $this->comparison_paths = $this->hashes = [];
    }

    /**
     * @param array<string, int> $reached see getNodesSecretsMayReach()
     * @psalm-capabilities read-props|write-this-props
     */
    private function removePathsOfSecrets(array $reached): void
    {
        foreach ($this->forward_edges as $from_id => $destinations) {
            if (isset($reached[$from_id])) {
                continue;
            }

            foreach ($destinations as $to_id => $path) {
                if ($path->added_taints === 0 && (~$path->removed_taints & ~self::COMPARED_SECRETS) === 0) {
                    unset($destinations[$to_id]);
                }
            }

            if ($destinations === []) {
                unset($this->forward_edges[$from_id]);
            } elseif (count($destinations) !== count($this->forward_edges[$from_id])) {
                $this->forward_edges[$from_id] = $destinations;
            }
        }
    }

    /**
     * Records the comparisons the sources of secrets and the hashes that are ones reach directly
     *
     * @param array<string, non-empty-list<string>> $operands_of_nodes
     * @return list<array{
     *     string,
     *     array{function: string, data: array{string, string|DataFlowNode, list<string>}|null, ...},
     * }> the operands the other hashes reach, and those secret ones reach through parameters and properties
     * @psalm-capabilities read-props|write-this-props|write-props
     */
    private function followSecrets(array $operands_of_nodes): array
    {
        $secrets = [];
        foreach ($this->sources as $id => $row) {
            $taints = $this->table->getTaints($row) & self::COMPARED_SECRETS;
            if ($taints !== 0) {
                $secrets[$id] = [$taints, $row, null];
            }
        }

        foreach ($this->hashes as $id => $hash) {
            if (isset($this->nodes[$id])) {
                $secrets[$id] = [TaintKind::SECRET_KEY, $this->nodes[$id], $hash];
            }
        }

        ksort($secrets);

        $compared_hashes = [];
        foreach ($secrets as $id => [$taints, $row, $hash]) {
            $reached = $this->getOperandsReached($id, $taints, $hash, $operands_of_nodes);
            foreach ($reached as $operand => [$is_direct, $trail]) {
                if ($is_direct && ($hash === null || $hash['is_secret'])) {
                    $this->compared_secrets[$this->getComparison($operand)]
                        ??= [$operand, $id, $row, $hash['function'] ?? null, $trail];
                } elseif ($hash !== null) {
                    $compared_hashes[] = [$operand, $hash];
                }
            }
        }

        return $compared_hashes;
    }

    /**
     * The first operand of the comparison of $operand
     *
     * @psalm-mutation-free
     */
    private function getComparison(string $operand): string
    {
        return min($operand, $this->compared_operands[$operand]);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function addPathToSink(string $from_id, DataFlowNode $sink, string $path_type): void
    {
        $row = $this->nodes[$from_id] ?? $this->sources[$from_id] ?? null;

        if ($row !== null) {
            $this->addPath($this->table->decode($from_id, $row), $sink, $path_type);
        }
    }

    /**
     * The nodes a secret may reach, found ignoring the calls and the keys it goes through: they are more than those
     * the resolution finds
     *
     * @return array<string, int> the secrets, by the ids of the nodes
     * @psalm-mutation-free
     */
    private function getNodesSecretsMayReach(): array
    {
        /** @var array<string, int> $reached */
        $reached = [];
        $queue = [];
        foreach ($this->sources as $id => $row) {
            $secrets = $this->table->getTaints($row) & self::COMPARED_SECRETS;
            if ($secrets !== 0) {
                $reached[$id] = $secrets;
                $queue[] = $id;
            }
        }

        // a path adds its taints to whatever goes through it
        foreach ($this->forward_edges as $destinations) {
            foreach ($destinations as $to_id => $path) {
                $secrets = $path->added_taints & self::COMPARED_SECRETS & ~($reached[$to_id] ?? 0);
                if ($secrets !== 0) {
                    $reached[$to_id] = ($reached[$to_id] ?? 0) | $secrets;
                    $queue[] = $to_id;
                }
            }
        }

        while (($id = array_pop($queue)) !== null) {
            $secrets = $reached[$id];

            $next = [];
            foreach ($this->forward_edges[$id] ?? [] as $to_id => $path) {
                $next[$to_id] = ($next[$to_id] ?? 0) | ($secrets & ~$path->removed_taints);
            }

            // a specialized node goes on as the node it specializes, and that node as each of its specializations
            $separator = strpos($id, self::SPECIALIZATION_SEPARATOR);
            if ($separator !== false) {
                $unspecialized_id = substr($id, 0, $separator);
                $next[$unspecialized_id] = ($next[$unspecialized_id] ?? 0) | $secrets;
            }

            foreach ($this->specializations[$id] ?? [] as $specialized_id) {
                $next[$specialized_id] = ($next[$specialized_id] ?? 0) | $secrets;
            }

            foreach ($next as $to_id => $to_secrets) {
                $known = $reached[$to_id] ?? 0;
                if (($to_secrets & ~$known) !== 0) {
                    $reached[$to_id] = $known | $to_secrets;
                    $queue[] = $to_id;
                }
            }
        }

        return $reached;
    }

    /**
     * The operands of comparisons what the node $start_id holds reaches inside its function-like and those it is
     * returned to, and if it is a secret hash, inside those given it and through properties
     *
     * @param array{is_secret: bool, ...}|null $hash null for the sources of secrets, whose other flows are resolved
     * @param array<string, non-empty-list<string>> $operands_of_nodes
     * @return array<string, array{bool, list<array{string, string}>}> whether not through a parameter or a property,
     *     and the nodes after $start_id a walk reaching it that way went through (see walkSecret())
     * @psalm-mutation-free
     */
    private function getOperandsReached(
        string $start_id,
        int $taints,
        ?array $hash,
        array $operands_of_nodes,
    ): array {
        $into_calls = $through_properties = $hash !== null && $hash['is_secret'];

        $operands = $this->walkSecret(
            $start_id,
            $taints,
            $into_calls,
            $through_properties,
            $hash === null || $hash['is_secret'] ? self::MAX_FOLLOWED_KEYS : self::MIN_FOLLOWED_KEYS,
            self::MAX_FOLLOWED_STATES,
            $operands_of_nodes,
        ) ?? $this->walkSecret(
            $start_id,
            $taints,
            $into_calls,
            $through_properties,
            self::MIN_FOLLOWED_KEYS,
            PHP_INT_MAX,
            $operands_of_nodes,
        ) ?? [];

        ksort($operands);

        return $operands;
    }

    /**
     * A call the walk enters through the specialized node of an argument (`f#1 specialized in <call>`) is left through
     * the specialized node of its return at the same call (`f specialized in <call>`): a secret a function-like is
     * given and returns, such as a helper hashing it, is as direct as the secret itself. A call entered through a
     * parameter without knowing the call (`f#1`) returns to every call, which the walk doesn't follow.
     *
     * @param array<string, non-empty-list<string>> $operands_of_nodes
     * @return array<string, array{bool, list<array{string, string}>}>|null by the operands reached, whether directly
     *     (see getOperandsReached()) and the nodes after $start_id the first walk reaching it so went through, with the
     *     types of the paths into them, for the trace of the issue; null if there are more than $max_states states
     * @psalm-mutation-free
     */
    private function walkSecret(
        string $start_id,
        int $taints,
        bool $into_calls,
        bool $through_properties,
        int $max_keys,
        int $max_states,
        array $operands_of_nodes,
    ): ?array {
        /** @var array<string, array{bool, int}> $operands the trail (see $trail) of the walk reaching each */
        $operands = [];
        /** @var array<string, array<string, int>> $visited */
        $visited = [$start_id => ['0' => $taints]];
        $states = 1;
        // each state: the index of the state it comes from, its node and the type of the path into it
        /** @var list<array{int, string, string}> $trail */
        $trail = [[-1, $start_id, '']];
        // the keys of the arrays it is in, the innermost last; the calls entered, as the ids of their return nodes and
        // their specialization keys, the innermost last; the specialization key of the call entered at a parameter
        /** @var list<array{string, list<string>, int, int, list<array{string, string}>, ?string, int}> $queue */
        $queue = [[$start_id, [], $taints, self::FOLLOWED_DIRECTLY, [], null, 0]];

        while (($state = array_pop($queue)) !== null) {
            [$id, $keys, $taints, $followed, $calls, $entered_call, $trail_index] = $state;

            // a call entered only to follow what it returns doesn't compare what it is given
            foreach ($into_calls || $calls === [] ? $operands_of_nodes[$id] ?? [] : [] as $operand) {
                foreach ($this->comparison_paths[$operand][$id] as $path_type) {
                    $is_direct = $followed === self::FOLLOWED_DIRECTLY;

                    if (self::getKeysAfter($keys, $path_type, $max_keys) === []
                        && (!isset($operands[$operand]) || ($is_direct && !$operands[$operand][0]))
                    ) {
                        $operands[$operand] = [$is_direct, $trail_index];
                    }
                }
            }

            $is_in_call = $followed > self::FOLLOWED_DIRECTLY && $followed <= self::MAX_FOLLOWED_CALLS;
            $returned_to = $calls === [] ? null : $calls[count($calls) - 1];
            $next = [];
            foreach ($this->forward_edges[$id] ?? [] as $to_id => $path) {
                $to_followed = $followed;
                $to_calls = $calls;

                if ($path->type === 'param') {
                    $to_followed++;

                    if ($entered_call !== null && $to_followed <= self::MAX_FOLLOWED_CALLS) {
                        $to_calls[] = [self::getReturnId($id), $entered_call];
                        $to_keys = $keys;
                    } else {
                        $to_keys = $into_calls && $to_followed <= self::MAX_FOLLOWED_CALLS ? $keys : null;
                    }
                } elseif ($path->type === 'return' && $is_in_call) {
                    // only to the call it was given at: to other calls too otherwise
                    $to_keys = $returned_to !== null && $returned_to[0] === $to_id ? $keys : null;
                } elseif ($path->type === 'property-assignment') {
                    $to_followed = self::FOLLOWED_THROUGH_PROPERTY;
                    $to_calls = [];
                    $to_keys = $through_properties && $keys === [] && $followed === self::FOLLOWED_DIRECTLY
                        ? $keys
                        : null;
                } elseif ($path->type === 'property-fetch') {
                    $to_keys = $followed === self::FOLLOWED_THROUGH_PROPERTY ? $keys : null;
                } else {
                    $to_keys = self::getKeysAfter($keys, $path->type, $max_keys);
                }

                if ($to_keys !== null
                    && ($this->isLocalOrReturned($to_id)
                        || ($path->type === 'property-assignment' && isset($this->nodes[$to_id])))
                ) {
                    $next[] = [
                        $to_id,
                        $to_keys,
                        $taints & ~$path->removed_taints,
                        $to_followed,
                        $to_calls,
                        null,
                        $path->type,
                    ];
                }
            }

            if (!str_contains($id, '#')) {
                if ($returned_to !== null && $returned_to[0] === $id) {
                    // what a call returns goes back to the call it was given at
                    $to_id = $id . self::SPECIALIZATION_SEPARATOR . $returned_to[1];

                    if (in_array($to_id, $this->specializations[$id] ?? [], true)) {
                        $next[] = [$to_id, $keys, $taints, $followed - 1, array_slice($calls, 0, -1), null, ''];
                    }
                } else {
                    // what a function-like returns goes to its specialized calls
                    foreach ($is_in_call ? [] : $this->specializations[$id] ?? [] as $to_id) {
                        $next[] = [$to_id, $keys, $taints, $followed, $calls, null, ''];
                    }
                }
            } elseif (!isset($this->forward_edges[$id]) && $followed < self::MAX_FOLLOWED_CALLS) {
                // what a specialized call is given goes to the parameter
                $separator = strpos($id, self::SPECIALIZATION_SEPARATOR);

                if ($separator !== false) {
                    $next[] = [
                        substr($id, 0, $separator),
                        $keys,
                        $taints,
                        $followed,
                        $calls,
                        substr($id, $separator + strlen(self::SPECIALIZATION_SEPARATOR)),
                        '',
                    ];
                }
            }

            foreach ($next as [$to_id, $to_keys, $to_taints, $to_followed, $to_calls, $to_entered_call, $path_type]) {
                $visited_key = $to_followed . implode("\0", $to_keys)
                    . "\1" . implode("\0", array_column($to_calls, 1))
                    . "\1" . ($to_entered_call ?? '');
                $known = $visited[$to_id][$visited_key] ?? null;

                if (($to_taints & ~($known ?? 0)) === 0) {
                    continue;
                }

                if ($known === null && ++$states > $max_states) {
                    return null;
                }

                $visited[$to_id][$visited_key] = ($known ?? 0) | $to_taints;
                $trail[] = [$trail_index, $to_id, $path_type];
                $queue[] = [$to_id, $to_keys, $to_taints, $to_followed, $to_calls, $to_entered_call, count($trail) - 1];
            }
        }

        $reached = [];
        foreach ($operands as $operand => [$is_direct, $index]) {
            $nodes = [];
            for (; $index > 0; $index = $trail[$index][0]) {
                $nodes[] = [$trail[$index][1], $trail[$index][2]];
            }

            $reached[$operand] = [$is_direct, array_reverse($nodes)];
        }

        return $reached;
    }

    /**
     * The id of the return node of the function-like of the parameter node $param_id (`f#1` => `f`)
     *
     * @psalm-pure
     */
    private static function getReturnId(string $param_id): string
    {
        $hash = strpos($param_id, '#');

        if ($hash === false) {
            return $param_id;
        }

        $end = $hash + 1;
        while ($end < strlen($param_id) && ctype_digit($param_id[$end])) {
            $end++;
        }

        return substr($param_id, 0, $hash) . substr($param_id, $end);
    }

    /**
     * @psalm-mutation-free
     */
    private function hasETags(): bool
    {
        foreach ($this->sources as $row) {
            if (in_array(strtolower($this->table->getLabel($row)), self::ETAG_SOURCES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The nodes with paths into each node
     *
     * @return array<string, non-empty-list<string>>
     * @psalm-mutation-free
     */
    private function getIncomingPaths(): array
    {
        $incoming = [];

        foreach ($this->forward_edges as $from_id => $destinations) {
            foreach ($destinations as $to_id => $_) {
                $incoming[$to_id][] = $from_id;
            }
        }

        return $incoming;
    }

    /**
     * Whether all that flows into the nodes does so inside the function-like, from the headers of ETags
     *
     * @param list<string> $ids
     * @param array<string, non-empty-list<string>> $incoming
     * @psalm-mutation-free
     */
    private function isETag(array $ids, array $incoming): bool
    {
        $visited = [];
        $is_etag = false;

        while (($id = array_pop($ids)) !== null) {
            if (isset($visited[$id])) {
                continue;
            }

            $visited[$id] = true;
            $separator = strpos($id, self::SPECIALIZATION_SEPARATOR);
            $source = $this->sources[$id] ?? null;

            if ($source !== null) {
                $label = strtolower($this->table->getLabel($source));

                if (!in_array($label, self::ETAG_SOURCES, true)) {
                    return false;
                }

                $is_etag = true;

                continue;
            }

            // what a call returns, a parameter or a property
            $shared_id = $separator === false ? $id : substr($id, 0, $separator);
            $is_shared = $separator === false && !$this->isLocalOrReturned($id);

            if ($is_shared
                || ($separator !== false && (isset($incoming[$shared_id]) || isset($this->sources[$shared_id])))
            ) {
                return false;
            }

            foreach ($incoming[$id] ?? [] as $from_id) {
                $path = $this->forward_edges[$from_id][$id] ?? null;

                if ($path !== null
                    && ($path->added_taints !== 0
                        || in_array($path->type, ['param', 'return', 'property-fetch', 'property-assignment'], true))
                ) {
                    return false;
                }

                $ids[] = $from_id;
            }

            // an unspecialized call
            if ($separator === false && isset($this->specializations[$id])) {
                return false;
            }
        }

        return $is_etag;
    }

    /**
     * The keys of the arrays what is in the arrays under $keys is in after a path, null if it doesn't take the path, or
     * if it isn't followed there
     *
     * @param list<string> $keys
     * @return list<string>|null
     * @psalm-pure
     */
    private static function getKeysAfter(array $keys, string $path_type, int $max_keys): ?array
    {
        if (str_starts_with($path_type, 'arrayvalue-assignment')) {
            return count($keys) < $max_keys
                ? [...$keys, substr($path_type, strlen('arrayvalue-assignment'))]
                : null;
        }

        if (str_starts_with($path_type, 'arrayvalue-fetch')) {
            // all that is in an array that is a secret, or in a string
            $assigned = array_pop($keys) ?? '';
            $fetched = substr($path_type, strlen('arrayvalue-fetch'));

            if ($assigned === '' || $fetched === '' || $fetched[0] !== '-') {
                return $keys;
            }

            return $assigned[0] === '-' && self::keysMayBeEqual(substr($assigned, 1), substr($fetched, 1))
                ? $keys
                : null;
        }

        return str_starts_with($path_type, 'arraykey-') || str_starts_with($path_type, 'property-') ? null : $keys;
    }

    /**
     * Whether the node is at a location, or what the virtual calls of a method get: not a property, a global variable
     * or a static one
     *
     * @psalm-mutation-free
     */
    private function isLocalOrReturned(string $id): bool
    {
        $separator = strpos($id, self::SPECIALIZATION_SEPARATOR);

        if ($separator !== false) {
            return !in_array(substr($id, 0, $separator), self::REPLACEMENT_PARAMS, true);
        }

        $row = $this->nodes[$id] ?? null;

        return $row !== null
            && ($this->table->hasLocation($row) || (str_starts_with($id, 'dispatch of ') && !str_contains($id, '#')));
    }

    /**
     * Links what is sent to a generator (see Generator::send()) to the yield expressions of the
     * generator function-likes it can come from, and what is sent to a generator delegating to another
     * (`yield from`) to the yield expressions of the latter.
     *
     * Which function-likes a generator can come from is only known once the whole graph is built: they
     * are the generator function-likes whose return nodes reach the parent nodes of the generator. The
     * search for them goes backwards from those parent nodes, matching the calls it leaves through
     * their arguments with the ones it entered through their returns, as the resolution walk does. A
     * link made during the search gives a node already searched from a new predecessor: the search goes
     * on from it matching any call, and the searches of the other sends that went through that node are
     * done again. It stops at the first such return node of each path: a generator a generator yields is
     * not linked, nor one from a function-like without a body (unknown origin).
     *
     * With the empty call stack, where any call matches, a node reaches every generator that the calls
     * matched exactly reach from it with another stack: the search skips the other stacks of a node it
     * reached with the empty one, and goes on from the states with the empty stack first. It only loses
     * links a stack made up by emptying it (past GENERATOR_SEND_CALL_DEPTH or GENERATOR_SEND_STACKS).
     *
     * What is sent to the generator of a specialized call goes into its specialization, so that it only
     * reaches that call's body walk.
     *
     * @param array<string, array<string, true>> $reverse see getReverseEdges()
     * @param-out array<string, array<string, true>> $reverse
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function linkGeneratorSends(array &$reverse): void
    {
        // the graphs of the forked workers are merged in any order: keep the edges added the same
        ksort($this->generator_sends);

        $reaching = $this->getNodesReachingGeneratorSentNodes($reverse);

        // the nodes of what generators receive: the only ones a link gives a new predecessor
        $receivers = [];

        foreach ($this->generator_sent_nodes as $received_node) {
            $receivers[$received_node->id] = true;
        }

        // What the searches of all the sends share:

        // node id => its unspecialized id and its specialization key
        $split = [];
        // node id => its origins in $reverse that are in $reaching, in the same order => the specialization key of the
        // call whose body the search leaves through its arguments there, or null
        $origins = [];
        // The call stacks entered through their returns, interned. Stack id => the specialization key of the call
        // entered last, the stack without it, its number of calls. 0 is the empty stack.
        $stack_keys = [''];
        $stack_parents = [0];
        $stack_depths = [0];
        // stack id => specialization key => the id of the stack with that call entered last
        $stack_children = [];

        // the sends to search for, in order, then the ones to search for again
        $send_ids = array_keys($this->generator_sends);
        $queued_sends = array_fill_keys($send_ids, true);
        // send id => the nodes of what generators receive (or their specializations) its search went through
        $searched_receivers = [];

        for ($send_index = 0; $send_index < count($send_ids); $send_index++) {
            $send_id = $send_ids[$send_index];
            unset($queued_sends[$send_id]);
            $generator_ids = $this->generator_sends[$send_id];
            ksort($generator_ids);

            $send_node = $this->table->decode($send_id, $this->nodes[$send_id]);

            /**
             * [node id, stack id], with the empty stack apart
             *
             * @var list<array{string, int}> $queue
             */
            $queue = [];
            /** @var list<array{string, int}> $empty_stack_queue */
            $empty_stack_queue = [];
            // node id => stack id => true
            $visited = [];
            $stacks_per_node = [];
            $searched = [];

            foreach ($generator_ids as $generator_id => $_) {
                if (!isset($reaching[$generator_id])) {
                    continue;
                }

                $empty_stack_queue[] = [$generator_id, 0];
                $visited[$generator_id][0] = true;
            }

            $searched_receivers[$send_id] = [];

            while (true) {
                if ($empty_stack_queue) {
                    [$id, $stack] = array_pop($empty_stack_queue);
                } elseif ($queue) {
                    [$id, $stack] = array_pop($queue);
                } else {
                    break;
                }

                if ($stack !== 0 && isset($visited[$id][0])) {
                    // reached with the empty stack since
                    continue;
                }

                $searched[$id] = true;

                [$unspecialized_id, $specialization_key] = $split[$id] ??= self::splitSpecializedId($id);

                if (isset($receivers[$unspecialized_id])) {
                    $searched_receivers[$send_id][$id] = true;
                }

                if (isset($this->generator_sent_nodes[$unspecialized_id])) {
                    $new_predecessors = $this->linkGeneratorSend(
                        $reverse,
                        $send_node,
                        $unspecialized_id,
                        $specialization_key,
                    );

                    // what the generator receives (never a specialized node) and its specialization are the only nodes
                    // whose origins the link changes
                    $received_id = $this->generator_sent_nodes[$unspecialized_id]->id;
                    unset($origins[$received_id]);

                    if ($specialization_key !== null) {
                        unset($origins[$received_id . self::SPECIALIZATION_SEPARATOR . $specialization_key]);
                    }

                    foreach ($new_predecessors as $linked_id => $from_id) {
                        // reached from $linked_id with any of its call stacks: any call matches
                        if (isset($searched[$linked_id]) && !isset($visited[$from_id][0])) {
                            $visited[$from_id][0] = true;
                            $stacks_per_node[$from_id] = ($stacks_per_node[$from_id] ?? 0) + 1;
                            $empty_stack_queue[] = [$from_id, 0];
                        }

                        foreach ($searched_receivers as $other_send_id => $other_receivers) {
                            if ($other_send_id !== $send_id
                                && isset($other_receivers[$linked_id])
                                && !isset($queued_sends[$other_send_id])
                            ) {
                                $send_ids[] = $other_send_id;
                                $queued_sends[$other_send_id] = true;
                            }
                        }
                    }

                    continue;
                }

                if (!isset($origins[$id])) {
                    $origins[$id] = [];
                    $call_prefix = $specialization_key === null ? $id . self::SPECIALIZATION_SEPARATOR : null;

                    foreach ($reverse[$id] ?? [] as $from_id => $_) {
                        if (!isset($reaching[$from_id])) {
                            // a specialization linked during the walk isn't in $reaching
                            $separator = strpos($from_id, self::SPECIALIZATION_SEPARATOR);

                            if ($separator === false || !isset($reaching[substr($from_id, 0, $separator)])) {
                                continue;
                            }
                        }

                        $origins[$id][$from_id] = $call_prefix !== null && str_starts_with($from_id, $call_prefix)
                            ? substr($from_id, strlen($call_prefix))
                            : null;
                    }
                }

                foreach ($origins[$id] as $from_id => $left_call) {
                    $from_stack = $stack;

                    if ($specialization_key !== null && $from_id === $unspecialized_id) {
                        // into the body of a call through its return
                        if ($stack_depths[$stack] >= self::GENERATOR_SEND_CALL_DEPTH) {
                            // too deep (recursion): any call matches
                            $from_stack = 0;
                        } elseif (isset($stack_children[$stack][$specialization_key])) {
                            $from_stack = $stack_children[$stack][$specialization_key];
                        } else {
                            $from_stack = count($stack_keys);
                            $stack_keys[] = $specialization_key;
                            $stack_parents[] = $stack;
                            $stack_depths[] = $stack_depths[$stack] + 1;
                            $stack_children[$stack][$specialization_key] = $from_stack;
                        }
                    } elseif ($left_call !== null && $stack !== 0) {
                        // out of a body through the arguments of a call: the one entered
                        if ($stack_keys[$stack] !== $left_call) {
                            continue;
                        }

                        $from_stack = $stack_parents[$stack];
                    }

                    if (!isset($visited[$from_id][$from_stack])
                        && ($stacks_per_node[$from_id] ?? 0) >= self::GENERATOR_SEND_STACKS
                    ) {
                        // a new call stack at a node with too many: any call matches
                        $from_stack = 0;
                    }

                    if (isset($visited[$from_id][$from_stack])
                        || ($from_stack !== 0 && isset($visited[$from_id][0]))
                    ) {
                        continue;
                    }

                    $visited[$from_id][$from_stack] = true;
                    $stacks_per_node[$from_id] = ($stacks_per_node[$from_id] ?? 0) + 1;

                    if ($from_stack === 0) {
                        $empty_stack_queue[] = [$from_id, 0];
                    } else {
                        $queue[] = [$from_id, $from_stack];
                    }
                }
            }
        }
    }

    /**
     * The nodes linkGeneratorSends() can reach a generator sent node from, walking $reverse: the ones reached from
     * the sent nodes the other way. Its walk from any other node finds nothing, so it skips them.
     *
     * The links it adds during the walk go from the node sent to a generator into the node of what the generator
     * receives, or into a specialization of it, so a node that reaches what a generator receives may reach a sent
     * node later: those count from the start.
     *
     * @param array<string, array<string, true>> $reverse see getReverseEdges()
     * @return array<string, true>
     * @psalm-mutation-free
     */
    private function getNodesReachingGeneratorSentNodes(array $reverse): array
    {
        $reaching = [];
        $queue = [];

        foreach ($this->generator_sent_nodes as $id => $received_node) {
            foreach ([$id, $received_node->id] as $start_id) {
                if (!isset($reaching[$start_id])) {
                    $reaching[$start_id] = true;
                    $queue[] = $start_id;
                }
            }
        }

        while ($queue) {
            $id = array_pop($queue);
            $targets = $this->forward_edges[$id] ?? [];

            // the specialization links go both ways in $reverse
            foreach ($reverse[$id] ?? [] as $linked_id => $_) {
                if (str_starts_with($linked_id, $id . self::SPECIALIZATION_SEPARATOR)
                    || str_starts_with($id, $linked_id . self::SPECIALIZATION_SEPARATOR)
                ) {
                    $targets[$linked_id] = true;
                }
            }

            foreach ($targets as $to_id => $_) {
                if (!isset($reaching[$to_id])) {
                    $reaching[$to_id] = true;
                    $queue[] = $to_id;
                }
            }
        }

        return $reaching;
    }

    /**
     * Links $send_node to what is sent to the generators of the function-like with the return node
     * $return_node_id, in the specialization $specialization_key if given.
     *
     * @param array<string, array<string, true>> $reverse see getReverseEdges()
     * @param-out array<string, array<string, true>> $reverse
     * @return array<string, string> the nodes that got a new predecessor in $reverse => that predecessor
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function linkGeneratorSend(
        array &$reverse,
        DataFlowNode $send_node,
        string $return_node_id,
        ?string $specialization_key,
    ): array {
        $sent_node = $this->generator_sent_nodes[$return_node_id];
        $new_predecessors = [];

        if ($specialization_key !== null) {
            $unspecialized_id = $sent_node->id;

            $sent_node = $sent_node->withSpecialization(
                $unspecialized_id . self::SPECIALIZATION_SEPARATOR . $specialization_key,
                $unspecialized_id,
                $specialization_key,
                null,
            );

            if (!isset($reverse[$unspecialized_id][$sent_node->id])) {
                $new_predecessors[$unspecialized_id] = $sent_node->id;
            }

            $this->addNode($sent_node);
            self::linkSpecialization($reverse, $sent_node->id);
        }

        $this->addPath($send_node, $sent_node, 'generator-send');

        if (!isset($reverse[$sent_node->id][$send_node->id])) {
            $reverse[$sent_node->id][$send_node->id] = true;
            $new_predecessors[$sent_node->id] = $send_node->id;
        }

        return $new_predecessors;
    }

    /**
     * The unspecialized id and the specialization key of the node $id, or $id and null if it is not specialized
     *
     * @return array{string, ?string}
     * @psalm-pure
     */
    private static function splitSpecializedId(string $id): array
    {
        $separator_pos = strpos($id, self::SPECIALIZATION_SEPARATOR);

        if ($separator_pos === false) {
            return [$id, null];
        }

        return [
            substr($id, 0, $separator_pos),
            substr($id, $separator_pos + strlen(self::SPECIALIZATION_SEPARATOR)),
        ];
    }

    /**
     * The edges of the graph from their destinations to their origins, with the specialization links (see
     * linkSpecialization()) in both directions, for linkGeneratorSends() (TaintFlowResolution computes its own).
     *
     * @return array<string, array<string, true>>
     * @psalm-capabilities read-props|write-refs
     */
    private function getReverseEdges(): array
    {
        $reverse = [];

        foreach ($this->forward_edges as $from_id => $destinations) {
            self::linkSpecialization($reverse, $from_id);

            foreach ($destinations as $to_id => $_) {
                $reverse[$to_id][$from_id] = true;
                self::linkSpecialization($reverse, $to_id);
            }
        }

        foreach ($this->nodes as $id => $row) {
            $unspecialized_id = $this->table->getUnspecializedId($id, $row);

            if ($unspecialized_id !== null) {
                $reverse[$id][$unspecialized_id] = true;
                $reverse[$unspecialized_id][$id] = true;
            }
        }

        // which call stacks a node is reached with first matters to linkGeneratorSends(), and the graphs of the
        // forked workers are merged in any order
        foreach ($reverse as &$origins) {
            ksort($origins, SORT_STRING);
        }

        unset($origins);

        return $reverse;
    }

    /**
     * If $id is a specialized node id, records a link between it and its unspecialized base in both directions
     *
     * @param array<string, array<string, true>> $reverse
     * @param-out array<string, array<string, true>> $reverse
     * @psalm-capabilities write-refs
     */
    private static function linkSpecialization(array &$reverse, string $id): void
    {
        $pos = strpos($id, self::SPECIALIZATION_SEPARATOR);

        if ($pos === false) {
            return;
        }

        $unspecialized_id = substr($id, 0, $pos);

        $reverse[$id][$unspecialized_id] = true;
        $reverse[$unspecialized_id][$id] = true;
    }

    /**
     * Reports the flow of taints $taints from $predecessor into $sink.
     */
    public function reportTaintedFlow(
        DataFlowNode $predecessor,
        DataFlowNode $sink,
        int $taints,
        Config $config,
        Codebase $codebase,
    ): void {
        if (isset($this->timing_sinks[$sink->id])) {
            $kind = ($taints & self::COMPARED_SECRETS) !== 0 ? 'secret' : 'input';

            foreach ($this->timing_sinks[$sink->id] as [$comparison, $part]) {
                $this->timing_flows[$comparison][$part][$kind] ??= [$predecessor, $sink];
            }

            return;
        }

        if ($sink->code_location
            && $config->reportIssueInFile('TaintedInput', $sink->code_location->file_path)
        ) {
            $issue_location = $sink->code_location;
        } elseif ($predecessor->code_location !== null) {
            $issue_location = $predecessor->code_location;

            // the values of an argument (see addArgumentValuesSink() and addArgumentKeySinks()) are reported like a
            // sink on the argument itself: where the argument comes from, when its parameter is declared where
            // issues aren't reported (a stub)
            $argument_location = $predecessor->taintSource?->code_location;
            $argument_id = $predecessor->unspecialized_id ?? $predecessor->id;
            if ($argument_location !== null
                && ($sink->id === $argument_id . '[*]' || str_starts_with($sink->id, $argument_id . "['"))
                && !$config->reportIssueInFile('TaintedInput', $issue_location->file_path)
            ) {
                $issue_location = $argument_location;
            }
        } else {
            return;
        }

        $issue_trace = $this->getIssueTrace($predecessor);
        $path = $this->getPredecessorPath($predecessor)
            . ' -> ' . $this->getSuccessorPath($sink);

        $max = $codebase->taint_count;
        for ($x = 0; $x < $max; $x++) {
            $t = 1 << $x;
            // both are reported as a tainted XPath query
            if (!($taints & $t) || ($t === TaintKind::INPUT_XPATH_LITERAL && ($taints & TaintKind::INPUT_XPATH))) {
                continue;
            }
            $issue = match ($t) {
                TaintKind::INPUT_CALLABLE => new TaintedCallable(
                    'Detected tainted text',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_UNSERIALIZE => new TaintedUnserialize(
                    'Detected tainted code passed to unserialize or similar',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_INCLUDE => new TaintedInclude(
                    'Detected tainted code passed to include or similar',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_EVAL => new TaintedEval(
                    'Detected tainted code passed to eval or similar',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_SQL => new TaintedSql(
                    'Detected tainted SQL',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_SQL_UNQUOTED => new TaintedSql(
                    'Detected tainted SQL outside of quotes',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_NOSQL => new TaintedNosql(
                    'Detected tainted NoSQL query',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_HTML => new TaintedHtml(
                    'Detected tainted HTML',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_HAS_QUOTES => new TaintedTextWithQuotes(
                    'Detected tainted text with possible quotes',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_HTML_ATTRIBUTE => new TaintedHtmlAttribute(
                    'Detected tainted unquoted attribute value',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_URL_SCHEME => new TaintedUrlScheme(
                    'Detected tainted URL scheme',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_SHELL => new TaintedShell(
                    'Detected tainted shell code',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::USER_SECRET => new TaintedUserSecret(
                    'Detected tainted user secret leaking',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::SYSTEM_SECRET => new TaintedSystemSecret(
                    'Detected tainted system secret leaking',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::SECRET_KEY => new TaintedTimingComparison(
                    'Detected a secret compared in a time that depends on how much of it the other value matches:'
                        . ' use hash_equals()',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_SSRF => new TaintedSSRF(
                    'Detected tainted network request',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_URL_COMPONENT => new TaintedUrlComponent(
                    'Detected tainted URL component',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_URL_PATH => new TaintedUrlPath(
                    'Detected tainted URL path segment',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_LDAP => new TaintedLdap(
                    'Detected tainted LDAP request',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_COOKIE => new TaintedCookie(
                    'Detected tainted cookie',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_FILE => new TaintedFile(
                    'Detected tainted file handling',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_HEADER => new TaintedHeader(
                    'Detected tainted header',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_REDIRECT => new TaintedRedirect(
                    'Detected tainted redirect target',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_XPATH, TaintKind::INPUT_XPATH_LITERAL => new TaintedXpath(
                    'Detected tainted xpath query',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_SLEEP => new TaintedSleep(
                    'Detected tainted sleep',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_EXTRACT => new TaintedExtract(
                    'Detected tainted extract',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                TaintKind::INPUT_LLM_PROMPT => new TaintedLlmPrompt(
                    'Detected tainted LLM prompt',
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
                default => new TaintedCustom(
                    'Detected tainted ' . $codebase->getCustomTaintName($t),
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
            };

            IssueBuffer::maybeAdd($issue);
        }
    }

    /**
     * Reports each comparison once, at the comparison: of a secret that reaches it directly, or else of a secret with
     * user input, or of a plain hash with user input or computed from it
     */
    private function reportTimingComparisons(): void
    {
        $comparisons = $this->compared_secrets + $this->timing_flows;
        ksort($comparisons);

        // a method may be analyzed for each class inheriting it
        $reported_locations = [];

        foreach ($comparisons as $comparison => $_) {
            $location = $this->table->decode($comparison, $this->comparison_operands[$comparison])->code_location;
            $found = $this->getTimingComparison($comparison);

            if ($location === null || $found === null) {
                continue;
            }

            $location_key = $location->file_path . ':' . $location->raw_file_start . '-' . $location->raw_file_end;

            if (isset($reported_locations[$location_key])) {
                continue;
            }

            $reported_locations[$location_key] = true;

            [$compared, $predecessor, $sink] = $found;

            IssueBuffer::maybeAdd(new TaintedTimingComparison(
                'Detected ' . $compared . ' compared in a time that depends on how much of it the other value matches:'
                    . ' use hash_equals()',
                $location,
                $this->getIssueTrace($predecessor),
                $this->getPredecessorPath($predecessor) . ' -> ' . $this->getSuccessorPath($sink),
            ));
        }

        $this->timing_flows = $this->timing_sinks = $this->compared_secrets = [];
        $this->comparison_operands = $this->compared_operands = [];
    }

    /**
     * What a comparison must not compare, and the flow reaching it, if any
     *
     * @return array{string, DataFlowNode, DataFlowNode}|null
     * @psalm-capabilities read-props
     */
    private function getTimingComparison(string $comparison): ?array
    {
        if (isset($this->compared_secrets[$comparison])) {
            [$operand, $secret_id, $row, $function, $trail] = $this->compared_secrets[$comparison];
            $secret = $this->table->decode($secret_id, $row);

            // the trace goes on through the nodes the secret was followed through to the comparison
            $predecessor = $secret;
            foreach ($trail as [$id, $path_type]) {
                $node_row = $this->nodes[$id] ?? $this->sources[$id] ?? null;

                if ($node_row !== null) {
                    $predecessor = $this->table->decode($id, $node_row)
                        ->withFlow(0, $predecessor, $path_type === '' ? [] : [$path_type], null);
                }
            }

            return [
                $function === null ? 'the secret of ' . self::describe($secret) : 'the result of ' . $function . '()',
                $predecessor,
                $this->table->decode($operand, $this->comparison_operands[$operand]),
            ];
        }

        $flows = $this->timing_flows[$comparison];
        $other = $this->compared_operands[$comparison];

        foreach ([[$comparison, $other], [$other, $comparison]] as [$operand, $compared_operand]) {
            if (isset($flows[$operand]['secret'], $flows[$compared_operand]['input'])) {
                $origin = $flows[$operand]['secret'][0];
                while ($origin->taintSource !== null && $origin->taintSource !== $origin) {
                    $origin = $origin->taintSource;
                }

                return ['the secret of ' . self::describe($origin), ...$flows[$compared_operand]['input']];
            }
        }

        foreach ($flows as $part => $flow) {
            if (str_starts_with($part, 'hash ') && isset($flow['input'])) {
                return ['the result of ' . substr($part, strlen('hash ')) . '()', ...$flow['input']];
            }
        }

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    private static function describe(DataFlowNode $node): string
    {
        return $node->label . ($node->code_location ? ' (' . $node->code_location->getShortSummary() . ')' : '');
    }
}
