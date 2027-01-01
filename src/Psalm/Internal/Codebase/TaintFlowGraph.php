<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Override;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\NodeTable;
use Psalm\Internal\DataFlow\Path;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Issue\TaintedCallable;
use Psalm\Issue\TaintedCookie;
use Psalm\Issue\TaintedCustom;
use Psalm\Issue\TaintedEval;
use Psalm\Issue\TaintedExtract;
use Psalm\Issue\TaintedFile;
use Psalm\Issue\TaintedHardcodedSecret;
use Psalm\Issue\TaintedHeader;
use Psalm\Issue\TaintedHtml;
use Psalm\Issue\TaintedHtmlAttribute;
use Psalm\Issue\TaintedInclude;
use Psalm\Issue\TaintedInput;
use Psalm\Issue\TaintedLdap;
use Psalm\Issue\TaintedLlmPrompt;
use Psalm\Issue\TaintedNosql;
use Psalm\Issue\TaintedPii;
use Psalm\Issue\TaintedRedirect;
use Psalm\Issue\TaintedSSRF;
use Psalm\Issue\TaintedShell;
use Psalm\Issue\TaintedSleep;
use Psalm\Issue\TaintedSql;
use Psalm\Issue\TaintedStackTrace;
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

use function abs;
use function array_column;
use function array_diff;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_key_last;
use function array_keys;
use function array_pop;
use function array_reverse;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function end;
use function explode;
use function gc_mem_caches;
use function get_object_vars;
use function implode;
use function in_array;
use function is_string;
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

    /** The secrets that must not reach a parameter stack traces print, reported as TaintedStackTrace */
    public const STACK_TRACE_SECRETS = TaintKind::USER_SECRET | TaintKind::SYSTEM_SECRET | TaintKind::SECRET_KEY;

    /** What must not reach a parameter stack traces print (see DataFlowNode::getForStackTrace()) */
    public const STACK_TRACE_TAINTS = self::STACK_TRACE_SECRETS | TaintKind::PII;

    /**
     * The separator DataFlowNode uses to build a specialized node id from its
     * unspecialized base id and specialization key (see DataFlowNode::make()).
     */
    public const SPECIALIZATION_SEPARATOR = ' specialized in ';

    /** The nodes of a body followed for each of its calls (see getFlowsOfCall()) */
    private const MAX_NODES_OF_CALL = 32;

    /**
     * How many closures an argument may go to at most, not counting those known to be given to the call it is in. Past
     * them, as for the callback every collection is mapped with, it goes to none: a closure hardly ever gets what is
     * passed to the hundreds of others.
     */
    private const MAX_CLOSURES_OF_ARGUMENT = 32;

    /**
     * How many nodes the copies of a parameter are looked for in (see mayHoldCopyOf())
     */
    private const MAX_COPIES_FOLLOWED = 64;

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
     * The nodes, sources and sinks are kept as rows of $table (see NodeTable), but those addNode() adds as they are
     * until encodeNodes(): many are added several times
     *
     * @var array<string, string|DataFlowNode>
     */
    private array $sources = [];

    /** @var array<string, string|DataFlowNode> */
    private array $nodes = [];

    /** @var array<string, string|DataFlowNode> */
    private array $sinks = [];

    /**
     * The sinks of the parameters stack traces print (see addStackTraceSink()), kept out of the graph until there is
     * a source of the secrets or the personal data they take
     *
     * @var array<string, string|DataFlowNode>
     */
    private array $stack_trace_sinks = [];

    /**
     * The nodes of the arguments of the parameters of $stack_trace_sinks, with the ids of their sinks and the lengths
     * of the paths to them
     *
     * @var array<string, array<string, int>>
     */
    private array $stack_trace_arguments = [];

    /**
     * The nodes of the variables of the parameters that may be given both objects and other values, and of those
     * assigned what a call returning both gives
     *
     * @var array<string, true>
     */
    private array $object_parameters = [];

    /**
     * The nodes of the variables of $object_parameters narrowed to objects => the node each narrows
     *
     * @var array<string, string>
     */
    private array $object_narrowings = [];

    /**
     * The node of a parameter that may be given both objects and other values => the node of an argument => whether the
     * argument is no object, each time its call is analyzed
     *
     * @var array<string, array<string, bool>>
     */
    private array $non_object_arguments = [];

    /**
     * The same for the values returned by a function-like that may return both objects and other values, by the node of
     * what it returns
     *
     * @var array<string, array<string, bool>>
     */
    private array $non_object_returns = [];

    private NodeTable $table;

    /** @var array<string, true> the ids of the nodes added since encodeNodes() */
    private array $added_nodes = [];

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
     * The same for what is only strings written in the code (see addLiteralGeneratorSend())
     *
     * @var array<string, array<string, true>>
     */
    private array $literal_generator_sends = [];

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
     * The ids of the nodes of the closures the code creates => the function-likes each is created in (see
     * addClosure())
     *
     * @var array<string, list<string>>
     */
    private array $closures = [];

    /**
     * The ids of the nodes of the closures the code creates => their parameters: the ids of their nodes, their names
     * and whether they are variadic (see linkClosureCalls())
     *
     * @var array<string, non-empty-array<int, array{string, string, bool}>>
     */
    private array $closure_params = [];

    /**
     * The ids of the nodes called without knowing which closure they hold => the ids of the nodes of the arguments,
     * with the offsets or names of the parameters they are for (see addClosureCallArgument())
     *
     * @var array<string, array<string, int|string>>
     */
    private array $closure_calls = [];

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
     * The operands of the comparisons taking the same time whatever they compare (hash_equals()): only the MACs they
     * check are followed (see connectTimingComparisons())
     *
     * @var array<string, true>
     */
    private array $constant_time_operands = [];

    /**
     * The operands of the comparisons of equality (`===`, `strcmp()`, hash_equals()), which may check a MAC (see
     * reportKeyedMacs())
     *
     * @var array<string, true>
     */
    private array $equality_operands = [];

    /**
     * The MACs keyed with a string written in the code (see HardcodedSecretSearch::findKeyOfMac()), by the first
     * operands of the comparisons checking them and the parts of the comparisons the sinks are (`mac <function>
     * <hash>`, see $timing_sinks): the flow of the string to the operand, and the sink of the operand
     *
     * @var array<string, array<string, array{DataFlowNode, DataFlowNode}>>
     */
    private array $mac_keys = [];

    /** The search of the strings written in the code, while the sinks of keys and the MACs are searched */
    private ?HardcodedSecretSearch $secret_search = null;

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
     * The sinks plugins gave a message of their own => the taints each message is reported for, and the message
     *
     * @var array<string, list<array{int, string}>>
     */
    private array $sink_messages = [];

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
     * it, with the offset of the variadic parameter of the override taking the arguments after its first. For what
     * the calls return, also the overrides removing taints depending on their arguments. Found once, only used while
     * analysing, so never serialized nor merged by addGraph().
     *
     * @var array<string, list<CallSpecializedOverride>>
     */
    private array $call_specialized_dispatches = [];

    /**
     * The sinks on the values and on the keys of the array taken by the parameter of an offset, in the methods that
     * may run instead of the one a virtual call names, by the id of that method and the offset (see
     * ArgumentAnalyzer::getOverrideArraySinks()). Found once, only used while analysing, so never serialized nor
     * merged by addGraph().
     *
     * @var array<string, array<int, array{int, array<array-key, int>}>>
     */
    private array $override_array_sinks = [];

    /**
     * The storages of the methods calling func_get_args() or the like that may run instead of the one a virtual call
     * names, by the id of that method and the id of their body (see FuncGetArgsTaints::getVariadicOverrides()). Found
     * once, only used while analysing, so never serialized nor merged by addGraph().
     *
     * @var array<string, array<string, MethodStorage>>
     */
    private array $variadic_overrides = [];

    /**
     * The ids of the nodes of the streams that hold what is written to them (see MemoryStreamTaints), by the path of
     * the file opening them. Only used while analysing, so never serialized nor merged by addGraph().
     *
     * @var array<string, list<string>>
     */
    private array $memory_streams = [];

    /**
     * The code each `psalm-suppress` of a taint issue other than TaintedInput covers, where an issue of it is
     * suppressed if reported: file path => (offset of the issue name => [issue name, start, end])
     *
     * @var array<string, array<int, array{string, int, int}>>
     */
    private array $suppressions = [];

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
     * The bodies of inherited methods not analyzed for the class of the object, whose nodes share those of the class
     * declaring the method (see addSharedBody()): lowercase id of the method => class => true
     *
     * @var array<string, array<string, true>>
     */
    private array $shared_bodies = [];

    /**
     * The files whose analysis was started in this process: file path => true
     *
     * @var array<string, true>
     */
    private array $analysed_files = [];

    /**
     * In an analysis of a file or of statements analysed before, the paths it has added again, as they were before it,
     * and null for those it was the first to add (see startFile() and startOtherState()): from id => to id => path
     *
     * @var ?array<string, array<string, ?Path>>
     */
    private ?array $earlier_paths = null;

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

        // last, as it takes longer than the checks above
        if (!$codebase->config->isInProjectDirs($storage->location->file_path)) {
            return null;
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

        return $node->withSpecialization($node->unspecialized_id, null, null);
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

        // what a recursive alias names holds no data flow
        foreach ($type->getRecursiveParts() ?? $type->getAtomicTypes() as $atomic_type) {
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
                $added = $this->addPathsFromParentNodes($node, $type_params[1], 'arrayvalue-assignment', $location)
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
                $this->addPath($parent_node, $node, $path_type);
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
                // its return (see ArgumentsAnalyzer::getByRefParamOutNodes()).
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

        $this->speculative_calls = [];
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function addNode(DataFlowNode $node): void
    {
        $this->nodes[$node->id] = $node;
        $this->added_nodes[$node->id] = true;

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
            || $to->id === DataFlowNode::VARIABLE_USE
            || $to->id === DataFlowNode::CLOSURE_USE
        ) {
            return;
        }

        // a key or a name in a path type can have a + too
        if (str_contains($path_type, '+') && preg_match(self::STEPS_REGEX, $path_type) === 1) {
            // each step leads to a node of its own, as two nodes have one path
            foreach (explode('|', $path_type) as $steps) {
                $step_node = $from;

                foreach (explode('+', $steps) as $step) {
                    $next_node = DataFlowNode::getForPathVariant($step_node->id, $step_node, $step);
                    $this->addNode($next_node);
                    parent::addPath($step_node, $next_node, $step);
                    $step_node = $next_node;
                }

                $this->keepEarlierPath($step_node->id, $to->id);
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

        $this->keepEarlierPath($from->id, $to->id);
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
     * Whether a variable whose nodes are $parent_nodes may hold the value of $node through copies: paths `=` from it
     * to local variables, and through either operand of a `??` (see DataFlowNode::mayHoldValueOf()). Other `=` paths,
     * such as those to the result of calling the value or to a cast of it, don't hold the value itself.
     *
     * @param array<string, DataFlowNode> $parent_nodes
     * @psalm-mutation-free
     */
    public function mayHoldCopyOf(array $parent_nodes, DataFlowNode $node): bool
    {
        if (DataFlowNode::mayHoldValueOf($parent_nodes, $node)) {
            return true;
        }

        $targets = [];

        foreach ($parent_nodes as $parent_node) {
            $targets[$parent_node->id] = true;
            $targets[$parent_node->getNarrowedNodeId() ?? $parent_node->id] = true;
        }

        $queue = [$node->id];
        $seen = [$node->id => true];

        for ($i = 0; isset($queue[$i]) && $i < self::MAX_COPIES_FOLLOWED; $i++) {
            foreach ($this->forward_edges[$queue[$i]] ?? [] as $to_id => $path) {
                if (isset($seen[$to_id])
                    || ($path->type !== 'coalesce'
                        && ($path->type !== '='
                            || !isset($this->nodes[$to_id])
                            || preg_match(
                                '/^\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D',
                                $this->table->getLabel($this->nodes[$to_id]),
                            ) !== 1))
                ) {
                    continue;
                }

                if (isset($targets[$to_id])) {
                    return true;
                }

                $seen[$to_id] = true;
                $queue[] = $to_id;
            }
        }

        return false;
    }

    /**
     * Starts an analysis of a file, which may have been analysed before, by itself or in another file including it:
     * a path it adds again replaces one it has added itself (see addPath()), not one of an earlier analysis.
     *
     * @return ?array<string, array<string, ?Path>> what to give to endAnalysis()
     * @psalm-external-mutation-free
     */
    public function startFile(string $file_path): ?array
    {
        $outer_paths = $this->earlier_paths;
        $this->earlier_paths = isset($this->analysed_files[$file_path]) ? [] : null;
        $this->analysed_files[$file_path] = true;

        return $outer_paths;
    }

    /**
     * Starts another analysis of statements from a state they can also run from, as a finally entered by an exception
     * and from the end of its try: as startFile(), it does not replace the paths of the analyses before it.
     *
     * @return ?array<string, array<string, ?Path>> what to give to endAnalysis()
     * @psalm-external-mutation-free
     */
    public function startOtherState(): ?array
    {
        $outer_paths = $this->earlier_paths;
        $this->earlier_paths = [];

        return $outer_paths;
    }

    /**
     * Ends the analysis of a file, or from another state: a flow can take the paths of any of the analyses, as those
     * of the graphs of two workers (see mergePath())
     *
     * @param ?array<string, array<string, ?Path>> $outer_paths what startFile() or startOtherState() returned
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function endAnalysis(?array $outer_paths): void
    {
        $earlier_paths = $this->earlier_paths ?? [];
        $this->earlier_paths = $outer_paths;

        foreach ($earlier_paths as $from_id => $paths) {
            $from = $this->nodes[$from_id] ?? $this->sources[$from_id] ?? null;

            foreach ($paths as $to_id => $path) {
                if ($path !== null && $path !== $this->forward_edges[$from_id][$to_id]) {
                    $this->mergePath($from_id, $from, $to_id, $path);
                }
            }
        }

        $this->encodeNodes();
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function encodeNodes(): void
    {
        foreach ($this->added_nodes as $id => $_) {
            $node = $this->nodes[$id] ?? null;

            if ($node instanceof DataFlowNode) {
                $this->nodes[$id] = $this->table->encode($node);
            }
        }

        $this->added_nodes = [];
    }

    /**
     * @psalm-external-mutation-free
     */
    private function keepEarlierPath(string $from_id, string $to_id): void
    {
        if ($this->earlier_paths !== null
            && !array_key_exists($to_id, $this->earlier_paths[$from_id] ?? [])
        ) {
            $this->earlier_paths[$from_id][$to_id] = $this->forward_edges[$from_id][$to_id] ?? null;
        }
    }

    /**
     * Whether adding a path `=` without taints from each of $from_nodes to $to, a node without location, would
     * change nothing: another path may have replaced one added before
     *
     * @param array<string, DataFlowNode> $from_nodes
     * @psalm-external-mutation-free
     */
    public function hasPlainPaths(array $from_nodes, DataFlowNode $to): bool
    {
        $path = $this->getPath('=', 0);

        foreach ($from_nodes as $from_node) {
            if ($from_node->id !== $to->id
                && ($this->forward_edges[$from_node->id][$to->id] ?? null) !== $path
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Adds a path between two nodes from the graph of another worker (see addGraph()), which may have added one
     * already, from another file: then a flow can take either. Whichever came first, so that the resolution doesn't
     * depend on the order the workers' graphs are merged in. (The analysis of a file adds a path again to replace
     * it, e.g. with the taints a call escapes: see addPath(). An earlier analysis of the file is as another worker:
     * see endAnalysis().)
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
     * Records that a string written in the code is sent to the generator with the parent nodes $generator_nodes: only
     * HardcodedSecretSearch follows it, and the graph isn't linked through it for the other taints.
     *
     * @param array<string, DataFlowNode> $generator_nodes
     * @psalm-external-mutation-free
     */
    public function addLiteralGeneratorSend(DataFlowNode $sent_node, array $generator_nodes): void
    {
        foreach ($generator_nodes as $generator_node) {
            $this->literal_generator_sends[$sent_node->id][$generator_node->id] = true;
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
        $row = $this->sources[$node->id] ?? null;
        $taints = self::withSecretKeys($node->taints) | ($row === null ? 0 : $this->table->getTaints($row));
        if ($taints !== $node->taints) {
            $node = $node->setTaints($taints);
        }

        $this->sources[$node->id] = $this->table->encode($node);
    }

    /**
     * @psalm-mutation-free
     */
    public function isSource(DataFlowNode $node): bool
    {
        return isset($this->sources[$node->id]);
    }

    /**
     * Adds the taints of the sink to those of a sink with its id, so narrowing a sink must go through setSink()
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addSink(DataFlowNode $node): void
    {
        // A complement doesn't ask for a key search. A separate sink with this id can ask for one explicitly.
        $taints = $node->taints < 0 ? $node->taints & ~TaintKind::HARDCODED_SECRET : $node->taints;
        $existing = $this->sinks[$node->id] ?? null;
        if ($existing !== null) {
            $taints |= $this->table->getTaints($existing);
        }

        $this->setSink($taints === $node->taints ? $node : $node->setTaints($taints));
    }

    /**
     * Reports the flows of $taints into the sink $sink_id with $message instead of the message of their issue
     *
     * @psalm-capabilities read-props|write-this-props
     */
    public function addSinkMessage(string $sink_id, int $taints, string $message): void
    {
        // the hook adding it runs again each time the expression is analysed again (loops, traits)
        if (!in_array([$taints, $message], $this->sink_messages[$sink_id] ?? [], true)) {
            $this->sink_messages[$sink_id][] = [$taints, $message];
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function setSink(DataFlowNode $node): void
    {
        $row = $this->table->encode($node);
        $this->sinks[$node->id] = $row;
        // in the rare case the sink is the _next_ node, this is necessary
        $this->nodes[$node->id] = $row;
    }

    /**
     * Records the code, from $start to $end in the file, that the taint issues of $suppressed_issues are suppressed
     * in: an issue is suppressed where it is reported, so a suppression on the call of a function with a sink of its
     * own does nothing. Suppressing TaintedInput stops the tracking of taints instead.
     *
     * @param array<int, string> $suppressed_issues the issue names of `psalm-suppress` tags, by offset
     * @psalm-external-mutation-free
     */
    public function addSuppressions(array $suppressed_issues, string $file_path, int $start, int $end): void
    {
        foreach ($suppressed_issues as $offset => $issue_type) {
            if ($issue_type !== 'TaintedInput' && str_starts_with($issue_type, 'Tainted')) {
                $this->suppressions[$file_path][$offset] = [$issue_type, $start, $end];
            }
        }
    }

    /**
     * Adds a taint issue, unless suppressed where it is reported (see addSuppressions())
     */
    private function addIssue(TaintedInput $issue): void
    {
        $offset = $issue->code_location->raw_file_start;
        $suppressed_issues = [];

        foreach ($this->suppressions[$issue->code_location->file_path] ?? [] as $position => [$type, $start, $end]) {
            if ($offset >= $start && $offset <= $end) {
                $suppressed_issues[$position] = $type;
            }
        }

        IssueBuffer::maybeAdd($issue, $suppressed_issues);
    }

    /**
     * Adds the sink of a parameter stack traces print, which takes only secrets and personal data, from the nodes of
     * its arguments. It goes in the graph only if one of those has a source (see addStackTraceSinks()): there is one
     * on every parameter.
     *
     * @param list<DataFlowNode> $arguments
     * @psalm-capabilities read-props|write-this-props|write-props
     */
    public function addStackTraceSink(DataFlowNode $sink, array $arguments): void
    {
        $this->stack_trace_sinks[$sink->id] = $this->table->encode($sink);

        foreach ($arguments as $argument) {
            $this->stack_trace_arguments[$argument->id][$sink->id] = $argument->code_location
                && $sink->code_location
                && $argument->code_location->file_path === $sink->code_location->file_path
                ? abs($sink->code_location->raw_line_number - $argument->code_location->raw_line_number)
                : 0;
        }
    }

    /**
     * Records the variable of a parameter that may be given both objects and other values, or assigned a call that may
     * return both
     *
     * @psalm-external-mutation-free
     */
    public function addObjectParameter(DataFlowNode $node): void
    {
        $this->object_parameters[$node->id] = true;
    }

    /**
     * Records whether an argument of a parameter that may be given both objects and other values may be an object
     *
     * @psalm-external-mutation-free
     */
    public function addArgument(DataFlowNode $argument, DataFlowNode $param, bool $may_be_object): void
    {
        $this->non_object_arguments[$param->id][$argument->id] = !$may_be_object
            && ($this->non_object_arguments[$param->id][$argument->id] ?? true);
    }

    /**
     * Records whether a value a function-like that may return both objects and other values returns may be an object
     *
     * @psalm-external-mutation-free
     */
    public function addReturnedValue(DataFlowNode $value, DataFlowNode $return, bool $may_be_object): void
    {
        $this->non_object_returns[$return->id][$value->id] = !$may_be_object
            && ($this->non_object_returns[$return->id][$value->id] ?? true);
    }

    /**
     * The parent nodes $parent_nodes of a variable narrowed to an object, with those of parameters and calls replaced
     * by nodes added to $graph, which only the objects given or returned reach (see separateObjectArguments())
     *
     * @param array<string, DataFlowNode> $parent_nodes
     * @return array<string, DataFlowNode>
     */
    public function narrowParametersToObjects(DataFlowGraph $graph, array $parent_nodes): array
    {
        $narrowed_nodes = [];

        foreach ($parent_nodes as $parent_node) {
            if (isset($this->object_parameters[$parent_node->getNarrowedNodeId() ?? $parent_node->id])
                && !isset($this->object_narrowings[$parent_node->id])
            ) {
                $narrowed_node = DataFlowNode::getForNarrowingToObject($parent_node);
                $graph->addNode($narrowed_node);
                $graph->addPath($parent_node, $narrowed_node, '=');
                $this->object_narrowings[$narrowed_node->id] = $parent_node->id;
                $parent_node = $narrowed_node;
            }

            $narrowed_nodes[$parent_node->id] = $parent_node;
        }

        return $narrowed_nodes;
    }

    /**
     * The parent nodes $parent_nodes of a variable a call may have changed, those of parameters replaced by
     * $changed_node, added to $graph: a string the parameter was given may be an object now (settype())
     *
     * @param array<string, DataFlowNode> $parent_nodes
     * @return array<string, DataFlowNode>
     */
    public function changeParameters(DataFlowGraph $graph, array $parent_nodes, DataFlowNode $changed_node): array
    {
        foreach ($parent_nodes as $id => $parent_node) {
            if (isset($this->object_parameters[$parent_node->getNarrowedNodeId() ?? $parent_node->id])) {
                $graph->addNode($changed_node);
                $graph->addPath($parent_node, $changed_node, '=');
                unset($parent_nodes[$id]);
                $parent_nodes[$changed_node->id] = $changed_node;
            }
        }

        return $parent_nodes;
    }

    /**
     * Keeps the arguments that are no objects from the parameters narrowed to objects: where a parameter is given any,
     * its narrowings get their flows from a copy of its nodes with the paths from the other arguments only. The same
     * for the variables assigned a call, and what the function-like called returns that is no object.
     *
     * @psalm-external-mutation-free
     */
    private function separateObjectArguments(): void
    {
        $narrowings = $this->object_narrowings;
        $this->object_parameters = [];
        $this->object_narrowings = [];

        $this->non_object_arguments = self::withoutObjects($this->non_object_arguments);
        $this->non_object_returns = self::withoutObjects($this->non_object_returns);

        if ($narrowings !== [] && ($this->non_object_arguments !== [] || $this->non_object_returns !== [])) {
            ksort($narrowings);
            $returns = [];
            $predecessors = $this->getPredecessorsOfParameters($narrowings, $returns);
            $variables = array_fill_keys($narrowings, true);
            $object_nodes = [];

            foreach ($narrowings as $narrowed_id => $id) {
                $object_id = $this->getObjectNode($id, $predecessors, $returns, $variables, $object_nodes);

                if ($object_id !== $id && isset($this->forward_edges[$id][$narrowed_id])) {
                    $this->forward_edges[$object_id][$narrowed_id] = $this->forward_edges[$id][$narrowed_id];
                    unset($this->forward_edges[$id][$narrowed_id]);
                }
            }
        }

        $this->non_object_arguments = [];
        $this->non_object_returns = [];
    }

    /**
     * The values of $values that are no objects, by the nodes that have any
     *
     * @param array<string, array<string, bool>> $values see $non_object_arguments
     * @return array<string, non-empty-array<string, bool>>
     * @psalm-pure
     */
    private static function withoutObjects(array $values): array
    {
        $non_objects = [];

        foreach ($values as $id => $are_no_objects) {
            $kept = array_filter($are_no_objects);

            if ($kept !== []) {
                $non_objects[$id] = $kept;
            }
        }

        return $non_objects;
    }

    /**
     * The nodes with a path to each of the nodes $ids of variables of parameters, to those the variables narrow, to
     * those of the parameters, with their specializations, and to the nodes of other parameters these get their
     * arguments from (that of the method a class inherits, or that a virtual call dispatches from). The same for
     * variables assigned a call, and the nodes of what the function-like called, or the method it inherits, returns,
     * which are added to $returns.
     *
     * @param array<string, string> $ids
     * @param array<string, true> $returns
     * @param-out array<string, true> $returns
     * @return array<string, list<string>> by the node the paths lead to
     * @psalm-capabilities read-props|write-refs
     */
    private function getPredecessorsOfParameters(array $ids, array &$returns): array
    {
        $params = [];
        foreach ($this->non_object_arguments as $param_id => $_) {
            $params[self::splitSpecializedId($param_id)[0]] = true;
        }

        $predecessors = [];
        $variables = array_fill_keys($ids, true);
        $added = $variables;
        $origins = self::getOrigins($this->forward_edges);

        while ($added !== []) {
            foreach ($added as $to_id => $_) {
                $predecessors[$to_id] = (array) ($origins[$to_id] ?? []);
            }

            $next = [];
            foreach ($added as $to_id => $_) {
                foreach ($predecessors[$to_id] as $from_id) {
                    $from_base_id = self::splitSpecializedId($from_id)[0];

                    $path = $this->forward_edges[$from_id][$to_id];
                    // the id of a node narrowing another ends with that of the other
                    $narrows = str_ends_with($to_id, $from_id);
                    $is_return = !$narrows && self::isReturnPath($path, isset($variables[$to_id]));

                    if ($is_return) {
                        $returns[$from_base_id] = true;
                    }

                    if (isset($predecessors[$from_base_id])
                        || (!$narrows
                            && !$is_return
                            && $path->type !== 'param'
                            && (!isset($params[$from_base_id])
                                || isset($returns[self::splitSpecializedId($to_id)[0]])))
                    ) {
                        continue;
                    }

                    foreach ([$from_base_id, ...($this->specializations[$from_base_id] ?? [])] as $param_id) {
                        $next[$param_id] = true;
                    }
                }
            }

            $added = $next;
        }

        return $predecessors;
    }

    /**
     * Whether a path gives what a function-like returns as it is, to the variable its call is assigned to, or as what
     * the method of a class inheriting it returns
     *
     * @psalm-pure
     */
    private static function isReturnPath(Path $path, bool $to_variable): bool
    {
        return $path->type === 'parent' || ($to_variable && $path->type === '=');
    }

    /**
     * The copy of the node $id of a parameter, of a variable of it, or of what a function-like returns, without the
     * paths from the arguments, or returned values, that are no objects, added to the graph; $id if it has none
     *
     * @param array<string, list<string>> $predecessors see getPredecessorsOfParameters()
     * @param array<string, true> $returns see getPredecessorsOfParameters()
     * @param array<string, true> $variables the nodes of the variables narrowed
     * @param array<string, string> $object_ids the ids of the copies, by those of the unspecialized nodes
     * @param-out array<string, string> $object_ids
     * @psalm-external-mutation-free
     */
    private function getObjectNode(
        string $id,
        array $predecessors,
        array $returns,
        array $variables,
        array &$object_ids,
    ): string {
        [$base_id, $specialization_key] = self::splitSpecializedId($id);
        $suffix = $specialization_key === null ? '' : self::SPECIALIZATION_SEPARATOR . $specialization_key;

        if (isset($object_ids[$base_id])) {
            return $object_ids[$base_id] . $suffix;
        }

        // a recursive call gives the parameter what it holds
        $object_ids[$base_id] = $base_id;
        $param_ids = [$base_id, ...array_values($this->specializations[$base_id] ?? [])];
        $paths = [];
        $has_others = false;

        foreach ($param_ids as $param_id) {
            if (isset($this->sources[$param_id])) {
                return $id;
            }

            foreach ($predecessors[$param_id] ?? [] as $from_id) {
                $path = $this->forward_edges[$from_id][$param_id];

                if (($path->type === 'arg' && isset($this->non_object_arguments[$param_id][$from_id]))
                    || ($path->type === 'return' && isset($this->non_object_returns[$param_id][$from_id]))
                ) {
                    $has_others = true;

                    continue;
                }

                $from_base_id = self::splitSpecializedId($from_id)[0];
                // what a function-like is given, or a call returns, may be converted to an object before it is returned
                $object_from_id = isset($predecessors[$from_base_id])
                    && ((!isset($returns[$from_base_id]) && !isset($returns[$base_id]))
                        || str_ends_with($param_id, $from_id)
                        || self::isReturnPath($path, isset($variables[$param_id])))
                        ? $this->getObjectNode($from_id, $predecessors, $returns, $variables, $object_ids)
                        : $from_id;
                $has_others = $has_others || $object_from_id !== $from_id;
                $paths[] = [$object_from_id, $param_id, $path];
            }
        }

        if (!$has_others) {
            return $id;
        }

        $copies = [];
        foreach ($param_ids as $param_id) {
            // the node of a parameter only given arguments by specialized calls isn't added
            if (isset($this->nodes[$param_id])) {
                $copy = DataFlowNode::getForObjectArguments($this->table->decode($param_id, $this->nodes[$param_id]));
                $this->addNode($copy);
                $copies[$param_id] = $copy->id;
                $copies[$base_id] = $copy->unspecialized_id ?? $copy->id;
            }
        }

        if ($copies === []) {
            return $id;
        }

        foreach ($paths as [$from_id, $param_id, $path]) {
            if (isset($copies[$param_id])) {
                $this->forward_edges[$from_id][$copies[$param_id]] = $path;
            }
        }

        $object_ids[$base_id] = $copies[$base_id];

        return $object_ids[$base_id] . $suffix;
    }

    /**
     * Puts the sinks of the parameters stack traces print in the graph, with the paths from their arguments that only
     * secrets and personal data take
     *
     * @psalm-capabilities read-props|write-this-props
     */
    private function addStackTraceSinks(): void
    {
        foreach ($this->stack_trace_sinks as $id => $row) {
            $this->sinks[$id] = $row;
            $this->nodes[$id] = $row;
        }

        $removed_taints = ~self::STACK_TRACE_TAINTS | TaintShadows::of(~self::STACK_TRACE_TAINTS);

        foreach ($this->stack_trace_arguments as $from_id => $sink_ids) {
            foreach ($sink_ids as $sink_id => $length) {
                if ($from_id !== $sink_id) {
                    $this->forward_edges[$from_id][$sink_id] = $this->getPath('arg', $length, 0, $removed_taints);
                }
            }
        }
    }

    /**
     * Takes the sinks of the parameters stack traces print out of the graph, with their specialization links, which
     * nothing leads to then
     *
     * @param array<string, string|non-empty-list<string>> $specialization_links
     * @param-out array<string, string|non-empty-list<string>> $specialization_links
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function removeStackTraceSinks(array &$specialization_links): void
    {
        foreach ($this->stack_trace_sinks as $id => $_) {
            unset($this->sinks[$id], $this->nodes[$id]);

            // the unspecialized id of a stack trace sink is linked to stack trace sinks only
            foreach ((array) ($specialization_links[$id] ?? []) as $linked_id) {
                unset($specialization_links[$linked_id]);
            }

            unset($specialization_links[$id]);
        }

        foreach ($this->stack_trace_arguments as $from_id => $sink_ids) {
            foreach ($sink_ids as $sink_id => $_) {
                unset($this->forward_edges[$from_id][$sink_id]);
            }

            if (($this->forward_edges[$from_id] ?? null) === []) {
                unset($this->forward_edges[$from_id]);
            }
        }

        $this->stack_trace_arguments = [];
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

        $method_ids = [];
        foreach ($this->cli_output_sinks as $sink_method_ids) {
            $method_ids += $sink_method_ids;
        }
        foreach ($this->cli_output_paths as $paths) {
            foreach ($paths as $path_method_ids) {
                $method_ids += $path_method_ids;
            }
        }

        $cli_only_methods = CliOutput::getCliOnlyMethods($codebase, $method_ids);
        if ($cli_only_methods === []) {
            return;
        }

        foreach ($this->cli_output_sinks as $sink_id => $method_ids) {
            if (isset($this->sinks[$sink_id]) && array_diff_key($method_ids, $cli_only_methods) === []) {
                $sink = $this->table->decode($sink_id, $this->sinks[$sink_id]);
                $this->setSink($sink->setTaints($sink->taints & ~CliOutput::HTML_TAINTS));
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
     * what only an array or an object can. Only the paths into that property lose them, and those under its name into
     * the node of any of the properties of the class (`Class::$*`): the other properties keep theirs.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function removeTaintsPropertyTypesCantHold(Codebase $codebase): void
    {
        $input_taints = $codebase->getInputTaints();
        $removed_taints_by_node = [];

        foreach ($this->forward_edges as $from_id => $destinations) {
            foreach ($destinations as $to_id => $path) {
                $property_id = $to_id;
                if (str_ends_with($to_id, '::$*')
                    && preg_match('/^arrayvalue-assignment-\'(\w+)\'$/', $path->type, $matches) === 1
                ) {
                    $property_id = substr($to_id, 0, -1) . $matches[1];
                }

                $removed_taints = $removed_taints_by_node[$property_id]
                    ??= self::getTaintsPropertyTypeCantHold($codebase, $property_id, $input_taints);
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
     * @param bool $is_constant_time whether it takes the same time whatever it compares: only a MAC it checks matters
     * @param bool $is_equality whether it compares two strings for equality, as a check of a MAC does
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addTimingComparison(
        array $first,
        array $second,
        bool $is_constant_time = false,
        bool $is_equality = false,
    ): void {
        $this->compared_operands[$first[0]->id] = $second[0]->id;
        $this->compared_operands[$second[0]->id] = $first[0]->id;

        if ($is_constant_time) {
            $this->constant_time_operands[$first[0]->id] = true;
            $this->constant_time_operands[$second[0]->id] = true;
        }

        if ($is_equality) {
            $this->equality_operands[$first[0]->id] = true;
            $this->equality_operands[$second[0]->id] = true;
        }

        foreach ([$first, $second] as [$operand, $paths]) {
            $this->comparison_operands[$operand->id] = $this->table->encode($operand);
            $known_paths = $this->comparison_paths[$operand->id] ?? [];

            // those of an earlier analysis of the file, for another file including it (see startFile())
            if ($this->earlier_paths !== null) {
                $paths = self::mergePathTypes($known_paths, $paths);
            }

            // the other ones of a comparison analyzed again, as in a loop
            $this->comparison_paths[$operand->id] = $paths + $known_paths;
        }
    }

    /**
     * The types of $paths, with those $known_paths has from the same nodes
     *
     * @param array<string, non-empty-list<string>> $known_paths
     * @param array<string, non-empty-list<string>> $paths
     * @return array<string, non-empty-list<string>>
     * @psalm-pure
     */
    private static function mergePathTypes(array $known_paths, array $paths): array
    {
        foreach (array_intersect_key($known_paths, $paths) as $from_id => $types) {
            $paths[$from_id] = array_values(array_unique([...$types, ...$paths[$from_id]]));
        }

        return $paths;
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
        $this->recordHash($result->id, [
            'function' => $function_id,
            'is_secret' => $is_secret,
            'data' => $data_sink ? [$data_sink->id, $this->table->encode($data_sink), array_keys($data)] : null,
        ]);
    }

    /**
     * Records a hash, with what the other analyses of its call hashed: those of a file included by several others
     *
     * @param array{
     *     function: string,
     *     is_secret: bool,
     *     data: array{string, string|DataFlowNode, list<string>}|null,
     * } $hash
     * @psalm-external-mutation-free
     */
    private function recordHash(string $id, array $hash): void
    {
        $known = $this->hashes[$id] ?? null;

        if ($known !== null) {
            $hash['is_secret'] = $hash['is_secret'] || $known['is_secret'];

            if ($hash['data'] === null) {
                $hash['data'] = $known['data'];
            } elseif ($known['data'] !== null) {
                $hash['data'][2] = array_values(array_unique([...$known['data'][2], ...$hash['data'][2]]));
            }
        }

        $this->hashes[$id] = $hash;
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
     * Records that $node is a closure created in the bodies of $creators, the closures around it and the function-like
     * they are in, as DataFlowNode::getFunctionLikeOfArgument() gives them: what another function-like calling it
     * gives it, the closure holds where it was created, not in that call (see TaintFlowResolution::walk()).
     *
     * @param list<string> $creators
     * @psalm-external-mutation-free
     */
    public function addClosure(DataFlowNode $node, array $creators): void
    {
        $this->closures[$node->id] = $creators;
    }

    /**
     * Records the parameters of the closure of $node: the ids of their nodes, their names and whether they are variadic
     *
     * @param non-empty-array<int, array{string, string, bool}> $params
     * @psalm-external-mutation-free
     */
    public function addClosureParams(DataFlowNode $node, array $params): void
    {
        $this->closure_params[$node->id] = $params;
    }

    /**
     * Records that what flows into $argument_node is given to the parameter $param of the closures $callee_nodes may
     * hold: its offset or its name, or `-1 - $offset` for an unpacked argument, which may give each parameter from
     * $offset on
     *
     * @param array<string, DataFlowNode> $callee_nodes
     * @psalm-external-mutation-free
     */
    public function addClosureCallArgument(
        DataFlowNode $argument_node,
        int|string $param,
        array $callee_nodes,
    ): void {
        foreach ($callee_nodes as $callee_node) {
            $this->closure_calls[$callee_node->id][$argument_node->id] = $param;
        }
    }

    /**
     * Links the arguments of the calls that don't know which closure they call to the parameters of the closures they
     * may call: which closures reach a call is only known once the whole graph is built (see ClosureCallSearch). An
     * argument of a call in the body of a specialized call goes only to the closures given to that call: if that call
     * is in the body of another specialized call, to those given to it by any call of that body.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function linkClosureCalls(): void
    {
        // argument node id => param node id => the specialized calls the argument leaves, '' for any => closure node id
        $links = [];

        if ($this->closure_calls !== [] && $this->closure_params !== []) {
            // the graphs of the forked workers are merged in any order: keep the edges added the same
            ksort($this->closure_params);

            $search = new ClosureCallSearch(
                $this->forward_edges,
                $this->specializations,
                $this->despecialized_calls,
                $this->shared_state,
                $this->closure_calls,
                array_keys($this->closure_params),
            );

            foreach ($this->closure_params as $closure_id => $params) {
                foreach ($search->find($closure_id) as [$callee_id, $call]) {
                    foreach ($this->closure_calls[$callee_id] as $argument_id => $argument_param) {
                        foreach ($params as $offset => [$param_id, , $is_variadic]) {
                            if (self::isGivenToParam($argument_param, $offset, $is_variadic, $params)) {
                                $links[$argument_id][$param_id][$call ?? ''] = $closure_id;
                            }
                        }
                    }
                }
            }
        }

        $this->closure_calls = [];
        $this->closure_params = [];
        ksort($links);

        foreach ($links as $argument_id => $params) {
            $argument_node = $this->table->decode($argument_id, $this->nodes[$argument_id]);
            $closures_in_any_call = [];

            foreach ($params as $calls) {
                if (isset($calls[''])) {
                    $closures_in_any_call[$calls['']] = true;
                }
            }

            if (count($closures_in_any_call) > self::MAX_CLOSURES_OF_ARGUMENT) {
                Perf\Collector::cap('taint.closures_of_argument');
                $closures_in_any_call = [];

                foreach ($params as $param_id => $_) {
                    unset($params[$param_id]['']);
                }
            }

            // a node with a path of its own isn't left through its specializations (see TaintFlowResolution::walk())
            $in_any_call = $closures_in_any_call !== [];

            foreach ($params as $param_id => $calls) {
                $param_node = $this->table->decode($param_id, $this->nodes[$param_id]);

                foreach ($in_any_call ? [null] : array_keys($calls) as $call) {
                    $from_node = $call === null ? $argument_node : $argument_node->withSpecialization(
                        $argument_id . self::SPECIALIZATION_SEPARATOR . $call,
                        $argument_id,
                        $call,
                    );

                    if ($call !== null) {
                        $this->addNode($from_node);
                    }

                    $this->addPath($from_node, $param_node, 'arg');
                }
            }
        }
    }

    /**
     * Whether what is given to $argument_param (see addClosureCallArgument()) is given to the parameter at $offset
     *
     * @param non-empty-array<int, array{string, string, bool}> $params see $closure_params
     * @psalm-pure
     */
    private static function isGivenToParam(
        int|string $argument_param,
        int $offset,
        bool $is_variadic,
        array $params,
    ): bool {
        if (is_string($argument_param)) {
            // a variadic parameter takes the arguments named after no other
            return $argument_param === $params[$offset][1]
                || ($is_variadic && !in_array($argument_param, array_column($params, 1), true));
        }

        return $argument_param < 0
            ? $is_variadic || $offset >= -1 - $argument_param
            : $offset === $argument_param || ($is_variadic && $offset < $argument_param);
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
     * Records the overrides that the virtual calls dispatching through $node go to with nodes of their own (see
     * $call_specialized_dispatches)
     *
     * @param list<CallSpecializedOverride> $overrides
     * @psalm-external-mutation-free
     */
    public function addCallSpecializedDispatch(DataFlowNode $node, array $overrides): void
    {
        $this->call_specialized_dispatches[$node->id] = $overrides;
    }

    /**
     * The overrides that the virtual calls dispatching through $node go to with nodes of their own, or null if they
     * weren't looked for yet (see $call_specialized_dispatches)
     *
     * @return list<CallSpecializedOverride>|null
     * @psalm-mutation-free
     */
    public function getCallSpecializedDispatch(DataFlowNode $node): ?array
    {
        return $this->call_specialized_dispatches[$node->id] ?? null;
    }

    /**
     * Records the sinks of the overrides of the method (see $override_array_sinks)
     *
     * @param array{int, array<array-key, int>} $sinks
     * @psalm-external-mutation-free
     */
    public function addOverrideArraySinks(string $method_id, int $offset, array $sinks): void
    {
        $this->override_array_sinks[$method_id][$offset] = $sinks;
    }

    /**
     * The sinks of the overrides of the method, or null if they weren't looked for yet (see $override_array_sinks)
     *
     * @return array{int, array<array-key, int>}|null
     * @psalm-mutation-free
     */
    public function getOverrideArraySinks(string $method_id, int $offset): ?array
    {
        return $this->override_array_sinks[$method_id][$offset] ?? null;
    }

    /**
     * Records the overrides of the method calling func_get_args() or the like (see $variadic_overrides)
     *
     * @param array<string, MethodStorage> $overrides
     * @psalm-external-mutation-free
     */
    public function addVariadicOverrides(string $method_id, array $overrides): void
    {
        $this->variadic_overrides[$method_id] = $overrides;
    }

    /**
     * The overrides of the method calling func_get_args() or the like, or null if they weren't looked for yet (see
     * $variadic_overrides)
     *
     * @return array<string, MethodStorage>|null
     * @psalm-mutation-free
     */
    public function getVariadicOverrides(string $method_id): ?array
    {
        return $this->variadic_overrides[$method_id] ?? null;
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
     * The sources of the flows that may carry one of $taints: those of a source that has one, or of all the sources if
     * an edge adds one
     *
     * @return array<string, string|DataFlowNode>
     * @psalm-capabilities read-props
     */
    private function getSourcesOf(int $taints): array
    {
        if (($this->getAddedTaints() & $taints) !== 0) {
            foreach ($this->forward_edges as $destinations) {
                foreach ($destinations as $path) {
                    if (($path->added_taints & $taints) !== 0) {
                        return $this->sources;
                    }
                }
            }
        }

        $sources = [];
        foreach ($this->sources as $id => $row) {
            if (($this->table->getTaints($row) & $taints) !== 0) {
                $sources[$id] = $row;
            }
        }

        return $sources;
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
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function __serialize(): array
    {
        $this->encodeNodes();

        $data = get_object_vars($this);
        unset(
            $data['table'],
            $data['added_nodes'],
            $data['nodes'],
            $data['sources'],
            $data['sinks'],
            $data['forward_edges'],
            $data['call_specialized_dispatches'],
            $data['override_array_sinks'],
            $data['variadic_overrides'],
            $data['memory_streams'],
            $data['keep_edges'],
            $data['object_parameters'],
            $data['output_streams'],
            $data['string_starts'],
            $data['database_statements'],
            $data['url_hosts'],
            $data['taint_validations'],
            $data['taint_validations_of_calls'],
            $data['canonical_paths'],
            $data['empty_arrays'],
            $data['empty_dispatches'],
            $data['analysed_files'],
            $data['earlier_paths'],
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

        /** @psalm-suppress MixedAssignment, DynamicPropertyAssignment */
        foreach ($data as $property => $value) {
            $this->{$property} = $value;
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
            $into[$id] ??= NodeTable::import($row, $strings, $files);
        }
    }

    /**
     * Adds the maps $maps to those of the same keys in $into, which keep their own values
     *
     * @template TKey of array-key
     * @template TValue
     * @param array<string, array<TKey, TValue>> $into
     * @param array<string, array<TKey, TValue>> $maps
     * @param-out array<string, array<TKey, TValue>> $into
     * @psalm-capabilities write-refs
     */
    private static function mergeMaps(array &$into, array $maps): void
    {
        foreach ($maps as $key => $map) {
            if (isset($into[$key])) {
                $into[$key] += $map;
            } else {
                $into[$key] = $map;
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
        $this->constant_time_operands += $other->constant_time_operands;
        $this->equality_operands += $other->equality_operands;

        foreach ($other->comparison_paths as $operand => $paths) {
            $known_paths = $this->comparison_paths[$operand] ?? [];
            $this->comparison_paths[$operand] = self::mergePathTypes($known_paths, $paths) + $known_paths;
        }

        foreach ($other->hashes as $id => $hash) {
            if ($hash['data'] !== null) {
                $hash['data'][1] = $import($hash['data'][1]);
            }

            $this->recordHash($id, $hash);
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addGraph(self $other): void
    {
        if ($this->table->isEmpty()
            && $this->nodes === []
            && $this->sources === []
            && $this->sinks === []
            && $this->stack_trace_sinks === []
        ) {
            // the rows of the first graph merged are rows of a copy of its table
            $this->table = clone $other->table;
            $this->sources = $other->sources;
            $this->sinks = $other->sinks;
            $this->nodes = $other->nodes;
            $this->stack_trace_sinks = $other->stack_trace_sinks;
            $strings = null;
            $files = null;
        } else {
            [$strings, $files] = $this->table->importTables($other->table);

            foreach ($other->sources as $id => $row) {
                $existing = $this->sources[$id] ?? null;
                if ($existing === null) {
                    $this->sources[$id] = NodeTable::import($row, $strings, $files);
                } elseif (($other->table->getTaints($row) & ~$this->table->getTaints($existing)) !== 0) {
                    $this->addSource($other->table->decode($id, $row));
                }
            }
            foreach ($other->sinks as $id => $row) {
                $existing = $this->sinks[$id] ?? null;
                if ($existing === null) {
                    $this->sinks[$id] = NodeTable::import($row, $strings, $files);
                } else {
                    $taints = $this->table->getTaints($existing);
                    $merged = $taints | $other->table->getTaints($row);
                    if ($merged !== $taints) {
                        $this->setSink($this->table->decode($id, $existing)->setTaints($merged));
                    }
                }
            }
            self::importRows($this->nodes, $other->nodes, $strings, $files);
            self::importRows($this->stack_trace_sinks, $other->stack_trace_sinks, $strings, $files);
        }

        self::mergeMaps($this->stack_trace_arguments, $other->stack_trace_arguments);

        foreach ($other->non_object_arguments as $param_id => $arguments) {
            foreach ($arguments as $argument_id => $is_no_object) {
                $this->non_object_arguments[$param_id][$argument_id] = $is_no_object
                    && ($this->non_object_arguments[$param_id][$argument_id] ?? true);
            }
        }

        foreach ($other->non_object_returns as $return_id => $values) {
            foreach ($values as $value_id => $is_no_object) {
                $this->non_object_returns[$return_id][$value_id] = $is_no_object
                    && ($this->non_object_returns[$return_id][$value_id] ?? true);
            }
        }

        $this->object_narrowings += $other->object_narrowings;

        self::mergeMaps($this->suppressions, $other->suppressions);

        foreach ($other->sink_messages as $sink_id => $messages) {
            foreach ($messages as $message) {
                if (!in_array($message, $this->sink_messages[$sink_id] ?? [], true)) {
                    $this->sink_messages[$sink_id][] = $message;
                }
            }
        }

        $this->addTimingComparisonsOf($other, $strings, $files);

        $this->specialized_calls += $other->specialized_calls;
        $this->generator_sent_nodes += $other->generator_sent_nodes;
        $this->shared_state += $other->shared_state;
        $this->closures += $other->closures;
        $this->closure_params += $other->closure_params;

        foreach ($other->closure_calls as $callee_id => $arguments) {
            $this->closure_calls[$callee_id] = ($this->closure_calls[$callee_id] ?? []) + $arguments;
        }

        self::mergeMaps($this->cli_output_sinks, $other->cli_output_sinks);

        foreach ($other->cli_output_paths as $from_id => $paths) {
            foreach ($paths as $to_id => $method_ids) {
                $this->cli_output_paths[$from_id][$to_id] = ($this->cli_output_paths[$from_id][$to_id] ?? [])
                    + $method_ids;
            }
        }

        self::mergeMaps($this->generator_sends, $other->generator_sends);
        self::mergeMaps($this->literal_generator_sends, $other->literal_generator_sends);
        self::mergeMaps($this->speculative_calls, $other->speculative_calls);
        self::mergeMaps($this->shared_bodies, $other->shared_bodies);

        $this->addPathsOf($other);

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

        self::mergeMaps($this->specializations, $other->specializations);
    }

    /**
     * Something this graph has that lets $other report more once added to it (see addGraph()), null if nothing
     *
     * @psalm-mutation-free
     */
    public function findUnknownIn(self $other): ?string
    {
        foreach ([
            [$this->sources, $other->sources],
            [$this->sinks, $other->sinks],
            [$this->stack_trace_sinks, $other->stack_trace_sinks],
            [$this->comparison_operands, $other->comparison_operands],
        ] as [$rows, $known_rows]) {
            foreach ($rows as $id => $row) {
                if (!isset($known_rows[$id])
                    || ($this->table->getTaints($row) & ~$other->table->getTaints($known_rows[$id])) !== 0
                ) {
                    return $id;
                }
            }
        }

        foreach ($this->forward_edges as $from_id => $paths) {
            foreach ($paths as $to_id => $path) {
                $known = $other->forward_edges[$from_id][$to_id] ?? null;

                if ($known !== null
                    && $known->type !== $path->type
                    // both give all of the value
                    && array_diff([$known->type, $path->type], ['=', 'param-out']) !== []
                ) {
                    // see mergePath()
                    $variant_id = $from_id . ' via ' . $path->type;
                    $known = isset($other->forward_edges[$variant_id][$to_id])
                        ? $other->forward_edges[$from_id][$variant_id] ?? null
                        : null;
                }

                // a flow takes what any of the paths between two nodes lets through
                if ($known === null
                    || ($path->added_taints & ~$known->added_taints) !== 0
                    || ($known->removed_taints & ~$path->removed_taints) !== 0
                    || ($path->restored_taints & ~$known->restored_taints) !== 0
                ) {
                    return $from_id . ' -> ' . $to_id;
                }
            }
        }

        foreach ($this->hashes as $id => $hash) {
            $known = $other->hashes[$id] ?? null;

            if ($known === null
                || ($hash['is_secret'] && !$known['is_secret'])
                || ($hash['data'] !== null && array_diff($hash['data'][2], $known['data'][2] ?? []) !== [])
            ) {
                return $id;
            }
        }

        foreach ($this->shared_bodies as $method_id => $classes) {
            if (array_diff_key($classes, $other->shared_bodies[$method_id] ?? []) !== []) {
                return $method_id;
            }
        }

        // a value that may be no object is the one kept
        foreach ([
            [$this->non_object_arguments, $other->non_object_arguments],
            [$this->non_object_returns, $other->non_object_returns],
        ] as [$values, $known_values]) {
            foreach ($values as $id => $ids) {
                foreach ($ids as $value_id => $is_no_object) {
                    if (($known_values[$id][$value_id] ?? true) && !$is_no_object) {
                        return $id . ' <- ' . $value_id;
                    }
                }
            }
        }

        foreach ($this->sink_messages as $id => $messages) {
            foreach ($messages as $message) {
                if (!in_array($message, $other->sink_messages[$id] ?? [], true)) {
                    return $id;
                }
            }
        }

        foreach ($this->comparison_paths as $operand => $paths) {
            foreach ($paths as $from_id => $types) {
                if (array_diff($types, $other->comparison_paths[$operand][$from_id] ?? []) !== []) {
                    return $from_id . ' -> ' . $operand;
                }
            }
        }

        foreach ($this->cli_output_paths as $from_id => $paths) {
            foreach ($paths as $to_id => $method_ids) {
                if (array_diff_key($method_ids, $other->cli_output_paths[$from_id][$to_id] ?? []) !== []) {
                    return $from_id . ' -> ' . $to_id;
                }
            }
        }

        foreach ([
            [$this->nodes, $other->nodes],
            [$this->object_narrowings, $other->object_narrowings],
            [$this->compared_operands, $other->compared_operands],
            [$this->constant_time_operands, $other->constant_time_operands],
            [$this->equality_operands, $other->equality_operands],
            [$this->specialized_calls, $other->specialized_calls],
            [$this->generator_sent_nodes, $other->generator_sent_nodes],
            [$this->shared_state, $other->shared_state],
            [$this->closures, $other->closures],
            [$this->closure_params, $other->closure_params],
        ] as [$map, $known_map]) {
            foreach ($map as $id => $_) {
                if (!isset($known_map[$id])) {
                    return $id;
                }
            }
        }

        foreach ([
            [$this->stack_trace_arguments, $other->stack_trace_arguments],
            [$this->suppressions, $other->suppressions],
            [$this->closure_calls, $other->closure_calls],
            [$this->cli_output_sinks, $other->cli_output_sinks],
            [$this->generator_sends, $other->generator_sends],
            [$this->literal_generator_sends, $other->literal_generator_sends],
            [$this->speculative_calls, $other->speculative_calls],
            [$this->specializations, $other->specializations],
        ] as [$maps, $known_maps]) {
            foreach ($maps as $id => $map) {
                if (array_diff_key($map, $known_maps[$id] ?? []) !== []) {
                    return $id;
                }
            }
        }

        return null;
    }

    /**
     * The trace and the path of the issue of a flow from $predecessor into $sink
     *
     * @return array{list<array{location: ?CodeLocation, label: string, entry_path_type: string}>, string}
     * @psalm-mutation-free
     */
    private static function describeFlow(DataFlowNode $predecessor, DataFlowNode $sink): array
    {
        return [
            self::getIssueTrace($predecessor),
            self::getPredecessorPath($predecessor) . ' -> ' . self::describe($sink),
        ];
    }

    /**
     * @psalm-mutation-free
     */
    private static function getPredecessorPath(DataFlowNode $source): string
    {
        $previous_source = $source->taintSource;

        if ($previous_source === null) {
            return self::describe($source);
        }

        if ($source->code_location
            && $previous_source->code_location
            && $previous_source->code_location->getHash() === $source->code_location->getHash()
            && $previous_source->taintSource
        ) {
            $previous_source = $previous_source->taintSource;
        }

        return self::getPredecessorPath($previous_source) . ' -> ' . self::describe($source);
    }

    /**
     * @return list<array{location: ?CodeLocation, label: string, entry_path_type: string}>
     * @psalm-mutation-free
     */
    private static function getIssueTrace(DataFlowNode $source): array
    {
        $trace = [];

        for ($node = $source; $node !== null; $node = $node->taintSource) {
            $path_types = $node->path_types;
            $trace[] = [
                'location' => $node->code_location,
                'label' => $node->label,
                'entry_path_type' => end($path_types) ?: '',
            ];
        }

        return array_reverse($trace);
    }

    public function connectSinksAndSources(
        Progress $progress,
        int $max_filter_states = TaintFlowResolution::MAX_FILTER_STATES,
    ): void {
        $progress->startPhase(Phase::TAINT_GRAPH_RESOLUTION);

        InheritedMethodTaints::analyzeBodiesOnFlows(ProjectAnalyzer::getInstance()->getCodebase(), $this);

        // The sinks of the parameters stack traces print (see addStackTraceSink()) are on every parameter and take only
        // secrets and personal data: resolved with the others, the walk would record them in every function-like any
        // flow enters, and replay them through each of its calls. They go in the graph only if one of those has a
        // source, before the graph is prepared, and are resolved first, by themselves, from those sources: only what
        // they enter is walked. The edges adding taints are all there already: the preparation adds none adding them.
        $stack_trace_sources = $this->stack_trace_sinks === [] ? [] : $this->getSourcesOf(self::STACK_TRACE_TAINTS);

        if ($stack_trace_sources !== []) {
            $this->addStackTraceSinks();
        } else {
            $this->stack_trace_arguments = [];
        }

        Perf\Collector::step('taint.prepare.sort');

        // the graph is dumped in the same order whichever order the analysis of the files added it in
        ksort($this->forward_edges);
        ksort($this->specializations);

        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();

        Perf\Collector::step('taint.prepare.cli_output');
        $this->removeCliOutputTaints($codebase);

        Perf\Collector::step('taint.prepare.property_types');

        // Without a class with a property bag, no node is of an element of one (see getTaintsPropertyTypeCantHold()):
        // most code bases have none, and the ids of the nodes of the whole graph needn't be read then
        foreach ($codebase->classlike_storage_provider->getAll() as $class_storage) {
            if ($class_storage->taint_property_bag !== null) {
                $this->removeTaintsPropertyTypesCantHold($codebase);

                break;
            }
        }

        Perf\Collector::step('taint.prepare.despecialize');
        $this->despecializeImpureCalls($codebase);

        if ($this->hasSendFromOutsideGenerators()) {
            Perf\Collector::step('taint.prepare.reverse_edges');
            $reverse = $this->getReverseEdges();
            Perf\Collector::step('taint.prepare.generator_sends');
            $this->linkGeneratorSends($reverse);
            unset($reverse);
        }

        Perf\Collector::step('taint.prepare.closure_calls');
        $this->linkClosureCalls();

        // the sinks of keys are taken out of the graph, which has no source for them (see HardcodedSecretSearch)
        $this->connectTimingComparisons($codebase, $this->takeKeySinks());

        Perf\Collector::step('taint.prepare.object_arguments');
        $this->separateObjectArguments();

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

        // Both resolutions take them: building them walks the whole graph, however few nodes the sources of the stack
        // trace sinks reach. An argument whose only path led to one of those sinks keeps its link, which leads nowhere
        // once the sink is taken out.
        $specialization_links = TaintFlowResolution::linkSpecializations(
            $this->forward_edges,
            $this->nodes,
            $this->sources,
            $this->table,
        );

        if ($stack_trace_sources !== []) {
            (new TaintFlowResolution(
                $this,
                $this->forward_edges,
                $this->nodes,
                $stack_trace_sources,
                array_intersect_key($this->sinks, $this->stack_trace_sinks),
                $this->specializations,
                $this->specialized_calls,
                $this->despecialized_calls,
                $this->impure_functions,
                $this->shared_state,
                $this->closures,
                $specialization_links,
                $this->table,
                Config::getInstance(),
                $project_analyzer,
                $codebase,
            ))->resolve($progress);

            $this->removeStackTraceSinks($specialization_links);
            gc_mem_caches();
        }

        unset($stack_trace_sources);
        $this->stack_trace_sinks = [];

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
            $this->closures,
            $specialization_links,
            $this->table,
            Config::getInstance(),
            $project_analyzer,
            $codebase,
            $max_filter_states,
        );

        unset($specialization_links);

        // the resolution changes its own copy of the edges and of the specializations: kept here too, both would stay
        // in memory for the whole resolution
        if (!$this->keep_edges) {
            $this->forward_edges = [];
        }

        $this->specializations = [];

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
     * The sinks of keys (TaintKind::HARDCODED_SECRET), which only HardcodedSecretSearch uses: the flows of the other
     * taints are resolved as without them. A complement has HARDCODED_SECRET only if a separate sink with its id asked
     * for it (addSink() takes it out of an added complement).
     *
     * @return array<string, DataFlowNode>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function takeKeySinks(): array
    {
        $key_sinks = [];

        foreach ($this->sinks as $id => $row) {
            $taints = $this->table->getTaints($row);

            if (($taints & TaintKind::HARDCODED_SECRET) === 0) {
                continue;
            }

            $sink = $this->table->decode($id, $row);
            $key_sinks[$id] = $sink->setTaints(TaintKind::HARDCODED_SECRET);

            $taints &= ~TaintKind::HARDCODED_SECRET;
            if ($taints === 0) {
                unset($this->sinks[$id]);
            } else {
                $this->sinks[$id] = $this->table->encode($sink->setTaints($taints));
            }
        }

        foreach (HardcodedSecretSearch::OPTION_SINKS as $param_id => $_) {
            foreach ($this->specializations[$param_id] ?? [] as $id) {
                $key_sinks[$id] = $this->table->decode($id, $this->nodes[$id])
                    ->setTaints(TaintKind::HARDCODED_SECRET);
            }
        }

        ksort($key_sinks);

        return $key_sinks;
    }

    /**
     * Reports the strings written in the code the sinks of keys $sinks may be given
     *
     * @param array<string, DataFlowNode> $sinks
     */
    private function reportHardcodedSecrets(array $sinks, Codebase $codebase): void
    {
        // the body of a trait or of an inherited method is analyzed for each class using or inheriting it
        $reported = [];

        foreach ($sinks as $sink_id => $sink) {
            $sink_key = self::getReportedId($sink_id, $codebase);
            $option = HardcodedSecretSearch::OPTION_SINKS[$sink->unspecialized_id ?? $sink_id] ?? null;
            $found = $this->getSecretSearch($codebase)->find($sink_id, $option === null ? [] : ["'" . $option . "'"]);

            foreach ($found as [$label, $location, $trail]) {
                $found_key = $label . ' ' . $location->file_path . ':' . $location->raw_file_start
                    . '-' . $location->raw_file_end;

                if (($reported[$sink_key][$found_key] ?? $sink_id) !== $sink_id) {
                    continue;
                }

                $reported[$sink_key][$found_key] = $sink_id;

                $this->reportTaintedFlow(
                    $this->getFlowOfFound($label, $location, $trail, $sink_id),
                    $sink,
                    TaintKind::HARDCODED_SECRET,
                    Config::getInstance(),
                    $codebase,
                );
            }
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    private function getSecretSearch(Codebase $codebase): HardcodedSecretSearch
    {
        if ($this->secret_search === null) {
            // the graphs of the forked workers are merged in any order
            ksort($this->literal_generator_sends);

            $this->secret_search = new HardcodedSecretSearch(
                $codebase,
                $this->table,
                $this->forward_edges,
                $this->nodes,
                $this->sources,
                $this->specializations,
                $this->shared_state,
                $this->literal_generator_sends,
            );
        }

        return $this->secret_search;
    }

    /**
     * The flow of a string written in the code HardcodedSecretSearch found, labelled $label, at $location, through the
     * nodes $trail to the node $to_id
     *
     * @param list<string> $trail
     * @psalm-mutation-free
     */
    private function getFlowOfFound(string $label, CodeLocation $location, array $trail, string $to_id): DataFlowNode
    {
        $node = DataFlowNode::getForTaint($label, $location, TaintKind::HARDCODED_SECRET);

        foreach ($trail as $id) {
            $row = $this->nodes[$id] ?? null;

            if ($row !== null && $id !== $to_id) {
                $node = $this->table->decode($id, $row)->withFlow(TaintKind::HARDCODED_SECRET, $node, []);
            }
        }

        return $node;
    }

    /**
     * Finds the secrets that reach the comparisons (see addTimingComparison()) directly, and adds the sinks of their
     * operands, only where they may be reached, as the resolution replays a sink inside a function-like for each of its
     * calls: for secrets and user input where a secret may reach one of them, and for user input where a plain hash
     * reaches the other, or is one of it.
     *
     * Removes the paths only secrets take, such as those of hashes, where no secret can reach: a path from a node
     * keeps its specializations (see connectSinksAndSources()), which changes how flows of user input leave them.
     * Before, it reports the strings written in the code the sinks of keys $key_sinks may be given, and finds the keys
     * of MACs, with one HardcodedSecretSearch: it is built for the first, and kept only for the second.
     *
     * Skips the search of the strings and keys if TaintedHardcodedSecret is disabled (see Config::isIssueDisabled()),
     * and does nothing but remove the paths if TaintedTimingComparison is too.
     *
     * @param array<string, DataFlowNode> $key_sinks
     */
    private function connectTimingComparisons(Codebase $codebase, array $key_sinks): void
    {
        $input_taints = $codebase->getInputTaints();
        Perf\Collector::step('taint.prepare.secrets_reach');
        [$reached, $leaving_paths_of_secrets] = $this->getNodesSecretsMayReach();

        $reports_hardcoded_secrets = !$codebase->config->isIssueDisabled('TaintedHardcodedSecret');

        if (!$reports_hardcoded_secrets && $codebase->config->isIssueDisabled('TaintedTimingComparison')) {
            Perf\Collector::step('taint.prepare.secret_paths');
            $this->removePathsOfSecrets($reached, $leaving_paths_of_secrets);
            $this->comparison_paths = [];
            $this->hashes = [];

            return;
        }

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

                if (isset($reached[$from_id]) && !isset($this->constant_time_operands[$operand])) {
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

        if ($reports_hardcoded_secrets) {
            Perf\Collector::step('taint.hardcoded_secrets');
            $this->reportHardcodedSecrets($key_sinks, $codebase);
            $this->secret_search?->forgetWrittenCode();
        }

        // A plain hash compared with user input is a MAC if what it hashes has a string written in the code (see
        // HardcodedSecretSearch::findKeyOfMac()), whatever the time of the comparison
        $mac_keys = [];
        if ($reports_hardcoded_secrets) {
            Perf\Collector::step('taint.prepare.mac_keys');
            foreach ($compared_hashes as $index => [$operand, $hash, $hash_id, $is_direct]) {
                // a MAC is checked for equality, and compared itself, not as what a parameter or a property holds
                if ($hash['data'] === null || !$is_direct || !isset($this->equality_operands[$operand])) {
                    continue;
                }
                $operand_node = $this->table->decode($operand, $this->comparison_operands[$operand]);
                $found = $operand_node->code_location === null ? null : $this->getSecretSearch($codebase)->findKeyOfMac(
                    $hash_id,
                    $operand,
                    $operand_node->code_location,
                    array_keys($this->comparison_paths[$operand]),
                );
                if ($found !== null) {
                    $mac_keys[$index] = [$this->getFlowOfFound(...$found, to_id: $operand), $operand_node];
                }
            }
        }

        Perf\Collector::step('taint.prepare.incoming_paths');
        $incoming = $compared_hashes !== [] && $this->hasETags()
            ? $this->secret_search?->getOrigins() ?? self::getOrigins($this->forward_edges)
            : null;
        $this->secret_search = null;

        // the paths only secrets take were followed above, and the graph hasn't changed since they were found
        Perf\Collector::step('taint.prepare.secret_paths');
        $this->removePathsOfSecrets($reached, $leaving_paths_of_secrets);
        Perf\Collector::step('taint.prepare.timing_sinks');

        foreach ($compared_hashes as $index => [$operand, $hash, $hash_id]) {
            $is_constant_time = isset($this->constant_time_operands[$operand]);
            $comparison = $this->getComparison($operand);
            $mac_key = $mac_keys[$index] ?? null;

            if ($is_constant_time && $mac_key === null) {
                continue;
            }

            $compared_operand = $this->compared_operands[$operand];
            $kind = 'hash ' . $hash['function'];

            $compared_ids = array_keys($this->comparison_paths[$compared_operand]);

            if ($incoming !== null && $this->isETag($compared_ids, $incoming)) {
                continue;
            }

            if ($compared_ids !== []) {
                $operand_taints[$compared_operand] = ($operand_taints[$compared_operand] ?? 0) | $input_taints;

                if (!$is_constant_time) {
                    $timing_sinks[$compared_operand][] = [$comparison, $kind];
                }

                if ($mac_key !== null) {
                    $part = 'mac ' . $hash['function'] . ' ' . $hash_id;
                    $timing_sinks[$compared_operand][] = [$comparison, $part];
                    $this->mac_keys[$comparison][$part] = $mac_key;
                }
            }

            // user input hashed only matters to a comparison taking a time that depends on it
            if ($hash['data'] !== null && !$is_constant_time) {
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
        $this->comparison_paths = [];
        $this->hashes = [];
    }

    /**
     * @param array<string, int> $reached see getNodesSecretsMayReach()
     * @param list<string> $from_ids the nodes paths only secrets take leave, see getNodesSecretsMayReach()
     * @psalm-capabilities read-props|write-this-props
     */
    private function removePathsOfSecrets(array $reached, array $from_ids): void
    {
        foreach ($from_ids as $from_id) {
            if (isset($reached[$from_id])) {
                continue;
            }

            $destinations = $this->forward_edges[$from_id];
            foreach ($destinations as $to_id => $path) {
                if (self::isPathOfSecrets($path)) {
                    unset($destinations[$to_id]);
                }
            }

            if ($destinations === []) {
                unset($this->forward_edges[$from_id]);
            } else {
                $this->forward_edges[$from_id] = $destinations;
            }
        }
    }

    /**
     * Whether only secrets take the path $path, such as that of a hash
     *
     * @psalm-pure
     */
    private static function isPathOfSecrets(Path $path): bool
    {
        return $path->added_taints === 0 && (~$path->removed_taints & ~self::COMPARED_SECRETS) === 0;
    }

    /**
     * Records the comparisons the sources of secrets and the hashes that are ones reach directly
     *
     * @param array<string, non-empty-list<string>> $operands_of_nodes
     * @return list<array{
     *     string,
     *     array{function: string, data: array{string, string|DataFlowNode, list<string>}|null, ...},
     *     string,
     *     bool,
     * }> the operands the other hashes reach, and those secret ones reach through parameters and properties, with
     *    the ids of the nodes of the hashes and whether not through a parameter or a property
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
                if ($is_direct
                    && ($hash === null || $hash['is_secret'])
                    && !isset($this->constant_time_operands[$operand])
                ) {
                    $this->compared_secrets[$this->getComparison($operand)]
                        ??= [$operand, $id, $row, $hash['function'] ?? null, $trail];
                } elseif ($hash !== null) {
                    $compared_hashes[] = [$operand, $hash, $id, $is_direct];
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
     * the resolution finds. The same walk over the edges finds the nodes paths only secrets take leave.
     *
     * @return array{array<string, int>, list<string>} the secrets, by the ids of the nodes, and the nodes paths only
     *     secrets take leave (see isPathOfSecrets())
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

        // most code bases have no path adding secrets, and the walk over the edges is needed only if one has a path
        // only secrets take
        $has_paths_of_secrets = false;
        foreach ($this->getRemovals() as $removed_taints => $_) {
            if ((~$removed_taints & ~self::COMPARED_SECRETS) === 0) {
                $has_paths_of_secrets = true;

                break;
            }
        }

        $leaving_paths_of_secrets = [];

        // a path adds its taints to whatever goes through it
        if ($has_paths_of_secrets || ($this->getAddedTaints() & self::COMPARED_SECRETS) !== 0) {
            foreach ($this->forward_edges as $from_id => $destinations) {
                $leaves_path_of_secrets = false;

                foreach ($destinations as $to_id => $path) {
                    if ($path->added_taints === 0) {
                        // see isPathOfSecrets(), inlined for the hundreds of thousands of edges
                        $leaves_path_of_secrets = $leaves_path_of_secrets
                            || (~$path->removed_taints & ~self::COMPARED_SECRETS) === 0;

                        continue;
                    }

                    $secrets = $path->added_taints & self::COMPARED_SECRETS & ~($reached[$to_id] ?? 0);
                    if ($secrets !== 0) {
                        $reached[$to_id] = ($reached[$to_id] ?? 0) | $secrets;
                        $queue[] = $to_id;
                    }
                }

                if ($leaves_path_of_secrets) {
                    $leaving_paths_of_secrets[] = $from_id;
                }
            }
        }

        while (($id = array_pop($queue)) !== null) {
            $secrets = $reached[$id];

            foreach ($this->forward_edges[$id] ?? [] as $to_id => $path) {
                $known = $reached[$to_id] ?? 0;
                if (($secrets & ~$path->removed_taints & ~$known) !== 0) {
                    $reached[$to_id] = $known | ($secrets & ~$path->removed_taints);
                    $queue[] = $to_id;
                }
            }

            // a specialized node goes on as the node it specializes, and that node as each of its specializations
            $linked_ids = $this->specializations[$id] ?? [];
            $separator = strpos($id, self::SPECIALIZATION_SEPARATOR);
            if ($separator !== false) {
                $linked_ids[] = substr($id, 0, $separator);
            }

            foreach ($linked_ids as $to_id) {
                $known = $reached[$to_id] ?? 0;
                if (($secrets & ~$known) !== 0) {
                    $reached[$to_id] = $known | $secrets;
                    $queue[] = $to_id;
                }
            }
        }

        return [$reached, $leaving_paths_of_secrets];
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
        $is_secret_hash = $hash !== null && $hash['is_secret'];

        $operands = $this->walkSecret(
            $start_id,
            $taints,
            $is_secret_hash,
            $hash === null || $is_secret_hash ? self::MAX_FOLLOWED_KEYS : self::MIN_FOLLOWED_KEYS,
            self::MAX_FOLLOWED_STATES,
            $operands_of_nodes,
        ) ?? $this->walkSecret(
            $start_id,
            $taints,
            $is_secret_hash,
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
        bool $is_secret_hash,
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
            foreach ($is_secret_hash || $calls === [] ? $operands_of_nodes[$id] ?? [] : [] as $operand) {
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
                        $to_calls[] = [DataFlowNode::getFunctionLikeOfArgument($id) ?? $id, $entered_call];
                        $to_keys = $keys;
                    } else {
                        $to_keys = $is_secret_hash && $to_followed <= self::MAX_FOLLOWED_CALLS ? $keys : null;
                    }
                } elseif ($path->type === 'return' && $is_in_call) {
                    // only to the call it was given at: to other calls too otherwise
                    $to_keys = $returned_to !== null && $returned_to[0] === $to_id ? $keys : null;
                } elseif ($path->type === 'property-assignment') {
                    $to_followed = self::FOLLOWED_THROUGH_PROPERTY;
                    $to_calls = [];
                    $to_keys = $is_secret_hash && $keys === [] && $followed === self::FOLLOWED_DIRECTLY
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
            } elseif ($followed < self::MAX_FOLLOWED_CALLS) {
                // what a specialized call is given goes to the parameter
                [$param_id, $specialization_key] = self::splitSpecializedId($id);

                if ($specialization_key !== null
                    && (!isset($this->forward_edges[$id]) || DataFlowNode::isGivenToBody($param_id))
                ) {
                    $next[] = [$param_id, $keys, $taints, $followed, $calls, $specialization_key, ''];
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
     * The nodes with paths into each node, in the order of $forward_edges: most have one, kept as its id, as an array
     * for each would take hundreds of MB
     *
     * @param array<string, array<string, Path>> $forward_edges
     * @return array<string, string|non-empty-list<string>>
     * @psalm-pure
     */
    public static function getOrigins(array $forward_edges): array
    {
        $origins = [];

        foreach ($forward_edges as $from_id => $destinations) {
            foreach ($destinations as $to_id => $_) {
                if (!isset($origins[$to_id])) {
                    $origins[$to_id] = $from_id;
                } elseif (is_string($origins[$to_id])) {
                    $origins[$to_id] = [$origins[$to_id], $from_id];
                } else {
                    $origins[$to_id][] = $from_id;
                }
            }
        }

        return $origins;
    }

    /**
     * Whether all that flows into the nodes does so inside the function-like, from the headers of ETags
     *
     * @param list<string> $ids
     * @param array<string, string|non-empty-list<string>> $incoming see getOrigins()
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
            $source = $this->sources[$id] ?? null;

            if ($source !== null) {
                $label = strtolower($this->table->getLabel($source));

                if (!in_array($label, self::ETAG_SOURCES, true)) {
                    return false;
                }

                $is_etag = true;

                continue;
            }

            [$unspecialized_id, $specialization_key] = self::splitSpecializedId($id);

            // what a call returns, a parameter, a property or an unspecialized call
            if ($specialization_key === null
                ? !$this->isLocalOrReturned($id) || isset($this->specializations[$id])
                : isset($incoming[$unspecialized_id]) || isset($this->sources[$unspecialized_id])
            ) {
                return false;
            }

            foreach ((array) ($incoming[$id] ?? []) as $from_id) {
                $path = $this->forward_edges[$from_id][$id] ?? null;

                if ($path !== null
                    && ($path->added_taints !== 0
                        || in_array($path->type, ['param', 'return', 'property-fetch', 'property-assignment'], true))
                ) {
                    return false;
                }

                $ids[] = $from_id;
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

            // the key of a foreach loop (`@<loop>`), or one that isn't known, may be any
            return str_starts_with($assigned, '-')
                && str_starts_with($fetched, '-')
                && !self::fetchMayTake(substr($assigned, 1), substr($fetched, 1))
                ? null
                : $keys;
        }

        if (str_starts_with($path_type, self::OVERWRITE_PREFIX)) {
            $overwritten = '-' . substr($path_type, strlen(self::OVERWRITE_PREFIX));

            return $keys !== [] && $keys[count($keys) - 1] === $overwritten ? null : $keys;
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
     * Whether something is sent to a generator. A `yield from` only passes on what its own generator is sent: without
     * a call of Generator::send(), the links of linkGeneratorSends() carry no taint, and their specializations would
     * only make isETag() see unspecialized calls. HardcodedSecretSearch follows the links from the strings written in
     * the code that are sent.
     *
     * @psalm-mutation-free
     */
    private function hasSendFromOutsideGenerators(): bool
    {
        if ($this->generator_sends === []) {
            return false;
        }

        if ($this->literal_generator_sends !== []) {
            return true;
        }

        $sent_ids = [];

        foreach ($this->generator_sent_nodes as $sent_node) {
            $sent_ids[$sent_node->id] = true;
        }

        return array_diff_key($this->generator_sends, $sent_ids) !== [];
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
     * @param array<string, string|array<string, true>> $reverse see getReverseEdges()
     * @param-out array<string, string|array<string, true>> $reverse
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
                if ($empty_stack_queue !== []) {
                    [$id, $stack] = array_pop($empty_stack_queue);
                } elseif ($queue !== []) {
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

                    $reverse_origins = $reverse[$id] ?? [];
                    $reverse_origins = is_string($reverse_origins) ? [$reverse_origins => true] : $reverse_origins;

                    foreach ($reverse_origins as $from_id => $_) {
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
     * @param array<string, string|array<string, true>> $reverse see getReverseEdges()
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
            $linked_ids = $reverse[$id] ?? [];

            foreach (is_string($linked_ids) ? [$linked_ids => true] : $linked_ids as $linked_id => $_) {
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
     * @param array<string, string|array<string, true>> $reverse see getReverseEdges()
     * @param-out array<string, string|array<string, true>> $reverse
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
            );

            if (!self::hasOrigin($reverse, $unspecialized_id, $sent_node->id)) {
                $new_predecessors[$unspecialized_id] = $sent_node->id;
            }

            $this->addNode($sent_node);
            self::linkSpecialization($reverse, $sent_node->id);
        }

        $this->addPath($send_node, $sent_node, 'generator-send');

        if (!self::hasOrigin($reverse, $sent_node->id, $send_node->id)) {
            self::addOrigin($reverse, $sent_node->id, $send_node->id);
            $new_predecessors[$sent_node->id] = $send_node->id;
        }

        return $new_predecessors;
    }

    /**
     * Records that the body of $method_id wasn't analyzed for $class, which inherits it: the calls on its objects take
     * nodes of that body (see InheritedMethodTaints), to be linked to those of the class declaring the method (see
     * linkSharedBodies()) unless the body is analyzed after all
     *
     * @psalm-external-mutation-free
     */
    public function addSharedBody(string $method_id, string $class): void
    {
        $this->shared_bodies[$method_id][$class] = true;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function removeSharedBody(string $method_id, string $class): void
    {
        unset($this->shared_bodies[$method_id][$class]);
    }

    /**
     * @return array<string, array<string, true>> lowercase id of the method => class => true, in the same order
     *     whichever order the files were analyzed in
     * @psalm-external-mutation-free
     */
    public function getSharedBodies(): array
    {
        ksort($this->shared_bodies);

        foreach ($this->shared_bodies as &$classes) {
            ksort($classes);
        }

        unset($classes);

        return $this->shared_bodies;
    }

    /**
     * If $id is the unspecialized id of a node calls share with a shared body (see addSharedBody()): the method, the
     * class, and the id of the node of the class declaring the method it stands for
     *
     * @return array{string, string, string}|null
     * @psalm-mutation-free
     */
    private function getSharedBodyOf(string $id): ?array
    {
        if (!str_contains($id, ' for ')
            || preg_match(
                '/^((?:\$this (?:in|out of) )?([^ #]+::[^ #]+)(?:#\d+| from .+)?) for ([^ ]+)((?: [a-z ]+)?)$/D',
                $id,
                $matches,
            ) !== 1
        ) {
            return null;
        }

        $method_id = strtolower($matches[2]);

        return isset($this->shared_bodies[$method_id][$matches[3]])
            ? [$method_id, $matches[3], $matches[1] . $matches[4]]
            : null;
    }

    /**
     * Whether the node of id $id of a shared body (see getSharedBodyOf()) is one of what the body returns, writes by
     * reference or leaves in its object, rather than of what it is given
     *
     * @psalm-pure
     */
    private static function isLeftByBody(string $id): bool
    {
        return str_starts_with($id, '$this out of ') || str_ends_with($id, ' out') || preg_match('/[# ]/', $id) !== 1;
    }

    /**
     * Where flows may go from a source to a sink, if the nodes of the shared bodies (see addSharedBody()) were those of
     * the class declaring the method: the methods they go through the body of, those of them whose nodes for a class
     * they take, and the properties and methods they take of each class (lowercase class => lowercase name, with its $
     * for a property => true).
     *
     * @return array{
     *     array<string, true>,
     *     array<string, array<string, true>>,
     *     array<string, array<string, true>>,
     * }
     * @psalm-capabilities read-props|write-refs
     */
    public function findSharedBodiesOnFlows(Codebase $codebase): array
    {
        // as linkSharedBodies() links them
        $links = [];

        foreach ($this->nodes as $id => $_) {
            if (!str_contains($id, ' for ')) {
                continue;
            }

            [$unspecialized_id] = self::splitSpecializedId($id);
            $body = $this->getSharedBodyOf($unspecialized_id);

            if ($body !== null) {
                if (self::isLeftByBody($body[2])) {
                    $links[$body[2]][$unspecialized_id] = true;
                } else {
                    $links[$unspecialized_id][$body[2]] = true;
                }
            }
        }

        $input_taints = $codebase->getInputTaints();
        // node id => the taints that may reach it
        $reached = [];
        $queue = [];

        foreach ($this->sources as $id => $row) {
            $taints = $this->table->getTaints($row);
            $reached[$id] = $taints | TaintShadows::of($taints);
            $queue[$id] = true;
        }

        /** @var array<string, list<string>> $reverse */
        $reverse = [];
        /** @var array<string, array<string, array{int, int}>> $transfers */
        $transfers = [];
        /** @var array<string, array<string, array{int, int}>|null> $call_flows */
        $call_flows = [];
        $walked = [];

        while ($queue) {
            $id = array_key_last($queue);
            unset($queue[$id]);
            $taints = $reached[$id];
            $next_ids = ($this->forward_edges[$id] ?? []) + ($links[$id] ?? []);
            [$unspecialized_id, $specialization_key] = self::splitSpecializedId($id);

            if ($specialization_key !== null) {
                // what a call returns goes on from it, not into the body again
                if (isset($this->forward_edges[$id]) && !DataFlowNode::isGivenToBody($unspecialized_id)) {
                    $call_flows[$unspecialized_id] ??= [];
                } elseif (!array_key_exists($unspecialized_id, $call_flows)) {
                    $call_flows[$unspecialized_id] = $this->getFlowsOfCall($unspecialized_id, $links);
                }

                if ($call_flows[$unspecialized_id] === null) {
                    $next_ids[$unspecialized_id] = true;
                } else {
                    foreach ($call_flows[$unspecialized_id] as $exit_id => $transfer) {
                        $exit_id = $this->specializations[$exit_id][$specialization_key] ?? null;

                        if ($exit_id !== null && !isset($next_ids[$exit_id])) {
                            $next_ids[$exit_id] = true;
                            $transfers[$id][$exit_id] = $transfer;
                        }
                    }
                }
            } else {
                foreach ($this->specializations[$id] ?? [] as $specialized_id) {
                    // a call doesn't take what the others give the parameter
                    if (isset($this->forward_edges[$specialized_id])) {
                        $next_ids[$specialized_id] = true;
                    }
                }

                // the property a class declares again isn't linked to its parents', which the body shared reads
                if (str_contains($id, '::$') && !str_contains($id, ' ')) {
                    [$class, $property] = explode('::$', $id, 2);

                    foreach (InstancePropertyAssignmentAnalyzer::getPropertyAncestors(
                        $codebase,
                        $class,
                        $property,
                    ) as $ancestor) {
                        $next_ids[$ancestor . '::$' . $property] = true;
                    }
                }
            }

            foreach ($next_ids as $next_id => $path) {
                if (!isset($walked[$id])) {
                    $reverse[$next_id][] = $id;
                }

                [$kept, $added] = $transfers[$id][$next_id]
                    ?? ($path instanceof Path ? self::getTransfer($path) : [TaintKind::ALL, 0]);

                // a flow of secrets doesn't become user input (see TaintFlowResolution::walkEdges())
                if (($taints & ($input_taints | TaintKind::ENCODED_INPUT)) === 0) {
                    $added &= ~($input_taints | TaintShadows::of($input_taints));
                }

                $next_taints = ($taints & $kept) | $added;
                $known_taints = $reached[$next_id] ?? 0;

                if (($next_taints & ~$known_taints) !== 0) {
                    $reached[$next_id] = $known_taints | $next_taints;
                    $queue[$next_id] = true;
                }
            }

            $walked[$id] = true;
        }

        // node id => the taints that may reach a sink from it
        $on_flows = [];

        foreach ($this->sinks as $id => $row) {
            $taints = $this->table->getTaints($row) & ($reached[$id] ?? 0) & ~TaintShadows::INTERNAL;

            if ($taints !== 0) {
                $on_flows[$id] = $taints;
                $queue[$id] = true;
            }
        }

        while ($queue) {
            $id = array_key_last($queue);
            unset($queue[$id]);

            foreach ($reverse[$id] ?? [] as $from_id) {
                $path = $this->forward_edges[$from_id][$id] ?? null;
                [$kept, $added] = $transfers[$from_id][$id]
                    ?? ($path !== null ? self::getTransfer($path) : [TaintKind::ALL, 0]);
                $taints = $reached[$from_id]
                    & (($added & $on_flows[$id]) !== 0 ? TaintKind::ALL : $on_flows[$id] & $kept);
                $known_taints = $on_flows[$from_id] ?? 0;

                if (($taints & ~$known_taints) !== 0) {
                    $on_flows[$from_id] = $known_taints | $taints;
                    $queue[$from_id] = true;
                }
            }
        }

        $methods = [];
        $classes = [];
        $members = [];

        foreach ($on_flows as $id => $_) {
            [$unspecialized_id] = self::splitSpecializedId($id);
            $body = $this->getSharedBodyOf($unspecialized_id);

            if ($body !== null) {
                $classes[$body[0]][$body[1]] = true;
            } elseif (preg_match(
                '/^([^ #]+)::(\$?)([^ #]+)(?:#\d+)?(?: out| inherited)?$/D',
                $unspecialized_id,
                $matches,
            ) === 1) {
                $members[strtolower($matches[1])][strtolower($matches[2] . $matches[3])] = true;

                if ($matches[2] === '') {
                    $methods[strtolower($matches[1] . '::' . $matches[3])] = true;
                }
            }
        }

        return [$methods, $classes, $members];
    }

    /**
     * The taints a flow keeps through $path, and those it may have past it whatever it had
     *
     * @return array{int, int}
     * @psalm-pure
     */
    private static function getTransfer(Path $path): array
    {
        $decoded_taints = DataFlowGraph::DECODED_TAINTS[$path->type] ?? 0;
        $added_taints = $path->added_taints | TaintShadows::restore($path->restored_taints) | $decoded_taints;

        if ($decoded_taints !== 0) {
            $added_taints |= TaintShadows::of($decoded_taints) | TaintKind::ENCODED_INPUT;
        }

        return [~$path->removed_taints, $added_taints & ~$path->removed_taints];
    }

    /**
     * What goes through the body of a function-like from its parameter $param_id, the same for all its calls
     * specialized: each exit, with the taints kept and added (see getTransfer()). Null if it isn't known without the
     * flows of the other calls, or the body is too large: most are those of builtins.
     *
     * @param array<string, array<string, true>> $links see findSharedBodiesOnFlows()
     * @return array<string, array{int, int}>|null
     * @psalm-mutation-free
     */
    private function getFlowsOfCall(string $param_id, array $links): ?array
    {
        $flows = [$param_id => [TaintKind::ALL, 0]];
        $queue = [$param_id];
        $exits = [];

        while ($queue) {
            $id = array_pop($queue);
            [$kept, $added] = $flows[$id];

            if (count($flows) > self::MAX_NODES_OF_CALL
                || isset($this->sinks[$id])
                || isset($this->shared_state[$id])
                || isset($this->closures[$id])
                || isset($links[$id])
                || str_contains($id, self::SPECIALIZATION_SEPARATOR)
                || DataFlowNode::isPropertyOrGlobal($id)
            ) {
                return null;
            }

            if ($id !== $param_id && isset($this->specializations[$id])) {
                $exits[$id] = $flows[$id];
            }

            foreach ($this->forward_edges[$id] ?? [] as $next_id => $path) {
                [$path_kept, $path_added] = self::getTransfer($path);
                [$known_kept, $known_added] = $flows[$next_id] ?? [0, 0];
                $flow = [$known_kept | ($kept & $path_kept), $known_added | ($added & $path_kept) | $path_added];

                if (!isset($flows[$next_id]) || $flow !== [$known_kept, $known_added]) {
                    $flows[$next_id] = $flow;
                    $queue[] = $next_id;
                }
            }
        }

        return $exits;
    }

    /**
     * Links the nodes of the bodies still shared (see addSharedBody()) to those of the class declaring the method: what
     * calls give goes to them, and what they return or write by reference comes from them
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function linkSharedBodies(): void
    {
        foreach (array_keys($this->nodes) as $id) {
            if (!str_contains($id, ' for ')) {
                continue;
            }

            [$unspecialized_id, $specialization_key] = self::splitSpecializedId($id);
            $body = $this->getSharedBodyOf($unspecialized_id);

            if ($body === null) {
                continue;
            }

            $node = $this->table->decode($id, $this->nodes[$id]);
            $declaring_node = $specialization_key === null
                ? $node->withSpecialization($body[2], null, null)
                : $node->withSpecialization(
                    $body[2] . self::SPECIALIZATION_SEPARATOR . $specialization_key,
                    $body[2],
                    $specialization_key,
                );

            if (!isset($this->nodes[$declaring_node->id])) {
                $this->addNode($declaring_node);
            }

            if (self::isLeftByBody($body[2])) {
                $this->addPath($declaring_node, $node, 'parent');
            } else {
                $this->addPath($node, $declaring_node, 'arg');
            }
        }

        $this->shared_bodies = [];
        $this->encodeNodes();
    }

    /**
     * The unspecialized id and the specialization key of the node $id, or $id and null if it is not specialized
     *
     * @return array{string, ?string}
     * @psalm-pure
     */
    public static function splitSpecializedId(string $id): array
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
     * linkSpecialization()) in both directions, for linkGeneratorSends() (TaintFlowResolution computes its own). A
     * single origin is kept as its id: most nodes have one, and an array for each would take hundreds of MB.
     *
     * @return array<string, string|array<string, true>>
     * @psalm-capabilities read-props|write-refs
     */
    private function getReverseEdges(): array
    {
        $reverse = [];

        // most ids are of no specialization: they are told apart here rather than by a call for each
        foreach ($this->forward_edges as $from_id => $destinations) {
            if (str_contains($from_id, self::SPECIALIZATION_SEPARATOR)) {
                self::linkSpecialization($reverse, $from_id);
            }

            foreach ($destinations as $to_id => $_) {
                // addOrigin(), inline: once per edge
                if (!isset($reverse[$to_id])) {
                    $reverse[$to_id] = $from_id;
                } elseif (!is_string($reverse[$to_id])) {
                    $reverse[$to_id][$from_id] = true;
                } elseif ($reverse[$to_id] !== $from_id) {
                    $reverse[$to_id] = [$reverse[$to_id] => true, $from_id => true];
                }

                if (str_contains($to_id, self::SPECIALIZATION_SEPARATOR)) {
                    self::linkSpecialization($reverse, $to_id);
                }
            }
        }

        foreach ($this->nodes as $id => $row) {
            // a row the table encodes is specialized only with the id of its specialization (see NodeTable::encode())
            if (is_string($row) && !str_contains($id, self::SPECIALIZATION_SEPARATOR)) {
                continue;
            }

            $unspecialized_id = $this->table->getUnspecializedId($id, $row);

            if ($unspecialized_id !== null) {
                self::addOrigin($reverse, $id, $unspecialized_id);
                self::addOrigin($reverse, $unspecialized_id, $id);
            }
        }

        // which call stacks a node is reached with first matters to linkGeneratorSends(), and the graphs of the
        // forked workers are merged in any order
        foreach ($reverse as &$origins) {
            if (!is_string($origins)) {
                ksort($origins, SORT_STRING);
            }
        }

        unset($origins);

        return $reverse;
    }

    /**
     * Records $from_id as an origin of $to_id in $reverse (see getReverseEdges())
     *
     * @param array<string, string|array<string, true>> $reverse
     * @param-out array<string, string|array<string, true>> $reverse
     * @psalm-capabilities write-refs
     */
    private static function addOrigin(array &$reverse, string $to_id, string $from_id): void
    {
        if (!isset($reverse[$to_id])) {
            $reverse[$to_id] = $from_id;
        } elseif (!is_string($reverse[$to_id])) {
            $reverse[$to_id][$from_id] = true;
        } elseif ($reverse[$to_id] !== $from_id) {
            $reverse[$to_id] = [$reverse[$to_id] => true, $from_id => true];
        }
    }

    /**
     * @param array<string, string|array<string, true>> $reverse see getReverseEdges()
     * @psalm-pure
     */
    private static function hasOrigin(array $reverse, string $to_id, string $from_id): bool
    {
        $origins = $reverse[$to_id] ?? null;

        return is_string($origins) ? $origins === $from_id : isset($origins[$from_id]);
    }

    /**
     * If $id is a specialized node id, records a link between it and its unspecialized base in both directions
     *
     * @param array<string, string|array<string, true>> $reverse
     * @param-out array<string, string|array<string, true>> $reverse
     * @psalm-capabilities write-refs
     */
    private static function linkSpecialization(array &$reverse, string $id): void
    {
        [$unspecialized_id, $specialization_key] = self::splitSpecializedId($id);

        if ($specialization_key === null) {
            return;
        }

        self::addOrigin($reverse, $id, $unspecialized_id);
        self::addOrigin($reverse, $unspecialized_id, $id);
    }

    /**
     * Where the flow from $predecessor into $sink is reported: at the sink, unless it is where issues aren't reported
     */
    private static function getIssueLocation(
        DataFlowNode $predecessor,
        DataFlowNode $sink,
        Config $config,
    ): ?CodeLocation {
        if ($sink->code_location
            && $config->reportIssueInFile('TaintedInput', $sink->code_location->file_path)
        ) {
            return $sink->code_location;
        }

        if ($predecessor->code_location === null) {
            return null;
        }

        // the values of an argument (see addArgumentValuesSink() and addArgumentKeySinks()) are reported like a
        // sink on the argument itself: where the argument comes from, when its parameter is declared where
        // issues aren't reported (a stub)
        $argument_location = $predecessor->taintSource?->code_location;
        $argument_id = $predecessor->unspecialized_id ?? $predecessor->id;
        if ($argument_location !== null
            && ($sink->id === $argument_id . '[*]' || str_starts_with($sink->id, $argument_id . "['"))
            && !$config->reportIssueInFile('TaintedInput', $predecessor->code_location->file_path)
        ) {
            return $argument_location;
        }

        return $predecessor->code_location;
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

        $issue_location = self::getIssueLocation($predecessor, $sink, $config);
        if ($issue_location === null) {
            return;
        }

        $flow = [$issue_location, ...self::describeFlow($predecessor, $sink)];

        if (DataFlowNode::isStackTrace($sink->id)) {
            if (($taints & TaintKind::PII) !== 0) {
                $this->addIssue(new TaintedPii(
                    'Detected personal data passed to a parameter that stack traces print: mark it'
                        . ' #[\\SensitiveParameter]',
                    ...$flow,
                ));
            }

            if (($taints & self::STACK_TRACE_SECRETS) !== 0) {
                $this->addIssue(new TaintedStackTrace(
                    'Detected a ' . match (true) {
                        ($taints & TaintKind::USER_SECRET) !== 0 => 'user secret',
                        ($taints & TaintKind::SYSTEM_SECRET) !== 0 => 'system secret',
                        default => 'secret key',
                    } . ' passed to a parameter that stack traces print: mark it #[\\SensitiveParameter]',
                    ...$flow,
                ));
            }

            return;
        }

        $max = $codebase->taint_count;
        for ($x = 0; $x < $max; $x++) {
            $t = 1 << $x;
            // both are reported as a tainted XPath query
            if (!($taints & $t) || ($t === TaintKind::INPUT_XPATH_LITERAL && ($taints & TaintKind::INPUT_XPATH))) {
                continue;
            }
            $issue = match ($t) {
                TaintKind::INPUT_CALLABLE => new TaintedCallable('Detected tainted text', ...$flow),
                TaintKind::INPUT_UNSERIALIZE => new TaintedUnserialize(
                    'Detected tainted code passed to unserialize or similar',
                    ...$flow,
                ),
                TaintKind::INPUT_INCLUDE => new TaintedInclude(
                    'Detected tainted code passed to include or similar',
                    ...$flow,
                ),
                TaintKind::INPUT_EVAL => new TaintedEval('Detected tainted code passed to eval or similar', ...$flow),
                TaintKind::INPUT_SQL => new TaintedSql('Detected tainted SQL', ...$flow),
                TaintKind::INPUT_SQL_UNQUOTED => new TaintedSql('Detected tainted SQL outside of quotes', ...$flow),
                TaintKind::INPUT_NOSQL => new TaintedNosql('Detected tainted NoSQL query', ...$flow),
                TaintKind::INPUT_HTML => new TaintedHtml('Detected tainted HTML', ...$flow),
                TaintKind::INPUT_HAS_QUOTES => new TaintedTextWithQuotes(
                    'Detected tainted text with possible quotes',
                    ...$flow,
                ),
                TaintKind::INPUT_HTML_ATTRIBUTE => new TaintedHtmlAttribute(
                    'Detected tainted unquoted attribute value',
                    ...$flow,
                ),
                TaintKind::INPUT_URL_SCHEME => new TaintedUrlScheme('Detected tainted URL scheme', ...$flow),
                TaintKind::INPUT_SHELL => new TaintedShell('Detected tainted shell code', ...$flow),
                TaintKind::USER_SECRET => new TaintedUserSecret('Detected tainted user secret leaking', ...$flow),
                TaintKind::SYSTEM_SECRET => new TaintedSystemSecret('Detected tainted system secret leaking', ...$flow),
                TaintKind::SECRET_KEY => new TaintedTimingComparison(
                    'Detected a secret compared in a time that depends on how much of it the other value matches:'
                        . ' use hash_equals()',
                    ...$flow,
                ),
                TaintKind::PII => new TaintedPii(
                    'Detected personal data written to a log, a debug output or another sink of personal data',
                    ...$flow,
                ),
                TaintKind::HARDCODED_SECRET => new TaintedHardcodedSecret(
                    'Detected a key, passphrase, IV, nonce or salt written in the code: anyone who has the code has it',
                    ...$flow,
                ),
                TaintKind::INPUT_SSRF => new TaintedSSRF('Detected tainted network request', ...$flow),
                TaintKind::INPUT_URL_COMPONENT => new TaintedUrlComponent('Detected tainted URL component', ...$flow),
                TaintKind::INPUT_URL_PATH => new TaintedUrlPath('Detected tainted URL path segment', ...$flow),
                TaintKind::INPUT_LDAP => new TaintedLdap('Detected tainted LDAP request', ...$flow),
                TaintKind::INPUT_COOKIE => new TaintedCookie('Detected tainted cookie', ...$flow),
                TaintKind::INPUT_FILE => new TaintedFile('Detected tainted file handling', ...$flow),
                TaintKind::INPUT_HEADER => new TaintedHeader('Detected tainted header', ...$flow),
                TaintKind::INPUT_REDIRECT => new TaintedRedirect('Detected tainted redirect target', ...$flow),
                TaintKind::INPUT_XPATH, TaintKind::INPUT_XPATH_LITERAL => new TaintedXpath(
                    'Detected tainted xpath query',
                    ...$flow,
                ),
                TaintKind::INPUT_SLEEP => new TaintedSleep('Detected tainted sleep', ...$flow),
                TaintKind::INPUT_EXTRACT => new TaintedExtract('Detected tainted extract', ...$flow),
                TaintKind::INPUT_LLM_PROMPT => new TaintedLlmPrompt('Detected tainted LLM prompt', ...$flow),
                default => new TaintedCustom('Detected tainted ' . $codebase->getCustomTaintName($t), ...$flow),
            };

            $message = $this->getSinkMessage($sink->id, $t);
            if ($message !== null) {
                $issue = new ($issue::class)($message, ...$flow);
            }

            $this->addIssue($issue);
        }
    }

    /**
     * What tells the node $id from the others in the flows reported: the same for all the classes a body is analyzed
     * for (see DataFlowNode::withoutClassOfBody()), and those `$this` calls a method they inherit on in it
     *
     * @psalm-capabilities read-props
     */
    public static function getReportedId(string $id, Codebase $codebase): string
    {
        $id = DataFlowNode::withoutClassOfBody($id);

        if (preg_match('/^(call to |)([^ :#]+)::([^ :#$-]+)/', $id, $matches) !== 1
            || !$codebase->classlike_storage_provider->has($matches[2])
        ) {
            return $id;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($matches[2], strtolower($matches[3])),
        );

        return $declaring_method_id === null
            ? $id
            : $matches[1] . (string) $declaring_method_id . substr($id, strlen($matches[0]));
    }

    /**
     * The message a plugin gave the sink for the taint $taint, the first in sort order if it gave several, as threads
     * add them in any order
     *
     * @psalm-capabilities read-props
     */
    private function getSinkMessage(string $sink_id, int $taint): ?string
    {
        $message = null;
        foreach ($this->sink_messages[$sink_id] ?? [] as [$taints, $sink_message]) {
            if (($taints & $taint) !== 0 && ($message === null || $sink_message < $message)) {
                $message = $sink_message;
            }
        }

        return $message;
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

            $this->addIssue(new TaintedTimingComparison(
                'Detected ' . $compared . ' compared in a time that depends on how much of it the other value matches:'
                    . ' use hash_equals()',
                $location,
                ...self::describeFlow($predecessor, $sink),
            ));
        }

        $this->reportKeyedMacs();

        $this->timing_flows = [];
        $this->timing_sinks = [];
        $this->compared_secrets = [];
        $this->comparison_operands = [];
        $this->compared_operands = [];
        $this->constant_time_operands = [];
        $this->equality_operands = [];
        $this->mac_keys = [];
    }

    /**
     * Reports each comparison of user input with a plain hash of a value joined with one written in the code: a MAC
     * anyone who has the code can compute, whatever the time of the comparison. User input reaches what the hash is
     * compared with (`mac <function> <hash>`), and a string written in the code what it is computed from (see
     * HardcodedSecretSearch::findKeyOfMac()).
     */
    private function reportKeyedMacs(): void
    {
        $timing_flows = $this->timing_flows;
        ksort($timing_flows);

        // a method may be analyzed for each class inheriting it
        $reported_locations = [];

        foreach ($timing_flows as $comparison => $flows) {
            foreach ($flows as $part => $flow) {
                $key = $this->mac_keys[$comparison][$part] ?? null;
                $location = $this->table->decode($comparison, $this->comparison_operands[$comparison])->code_location;

                if ($key === null || !isset($flow['input']) || $location === null) {
                    continue;
                }

                $location_key = $location->file_path . ':' . $location->raw_file_start . '-' . $location->raw_file_end;

                if (isset($reported_locations[$location_key])) {
                    continue;
                }

                $reported_locations[$location_key] = true;

                [$predecessor, $sink] = $key;

                $function = explode(' ', $part)[1] ?? '';

                $this->addIssue(new TaintedHardcodedSecret(
                    'Detected user input compared with the result of ' . $function . '() of a value joined with one'
                        . ' written in the code: a MAC whose key anyone who has the code has',
                    $location,
                    ...self::describeFlow($predecessor, $sink),
                ));
            }
        }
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
                        ->withFlow(0, $predecessor, $path_type === '' ? [] : [$path_type]);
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
                while ($origin->taintSource !== null) {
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
