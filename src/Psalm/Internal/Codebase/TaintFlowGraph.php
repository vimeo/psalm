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

use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_pop;
use function array_unshift;
use function array_values;
use function count;
use function end;
use function explode;
use function get_object_vars;
use function implode;
use function ksort;
use function min;
use function pack;
use function preg_match;
use function sort;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function unpack;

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
     * The name of the property an object tracked per object (see ReceiverPropertyTaints) holds its properties under,
     * as an array of them under their names: no property of PHP has it
     */
    public const OBJECT_PROPERTIES = '{properties}';

    /**
     * Max nodes the search for where an object comes from walks (see getObjectOrigins()). Past it, the object may be
     * any.
     */
    private const OBJECT_ORIGIN_SEARCH_NODES = 20_000;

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
     * The ids of the nodes the virtual calls of a method would dispatch to its overrides through, when no class
     * extending its class overrides it (see MethodCallReturnTypeFetcher::getReturnDispatchNode()): not added, so that
     * the calls don't go to a node going nowhere, but remembered, so that they don't look for the overrides again. Only
     * used while analysing, so never merged by addGraph().
     *
     * @var array<string, true>
     */
    private array $empty_dispatches = [];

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
     * The nodes of the objects tracked per object where they are constructed (see addObjectOrigin()) => the classes
     * the object is of (lowercase: its own and its parents)
     *
     * @var array<string, list<string>>
     */
    private array $object_origins = [];

    /**
     * The nodes of what code the analysis doesn't see may get (see addObjectEscape()): the objects it may hold escape
     *
     * @var array<string, true>
     */
    private array $object_escapes = [];

    /**
     * The function-likes (lowercase id, and class) => [the class whose objects the body runs on (lowercase), if a method, whether
     * code the analysis doesn't see may call it, the nodes the body takes its parameters and `$this` from]: see
     * addFunctionEntries()
     *
     * @var array<string, array{?string, bool, array<string, true>}>
     */
    private array $function_entries = [];

    /**
     * The writes to the properties of objects tracked per object (see addObjectWrite()): [the node of what is written,
     * the nodes writing it through the class, the nodes of the object, the node through which it leaves the calls of
     * the method writing it to `$this`, if it doesn't link into the objects]
     *
     * @var list<array{string, list<string>, list<string>, ?string}>
     */
    private array $object_writes = [];

    /**
     * The function-likes (see CodeUseGraph::functionLikeNodeForStorage()) of methods of classes tracked per object (see
     * ReceiverPropertyTaints), whose calls stay specialized when they write the properties of their object: what they
     * write goes into the object of the call (see ReceiverPropertyTaints::getThisExitNode()), and leaves the call to
     * the class (see shareThisWrites()) => whether it is a constructor, whose calls aren't specialized otherwise
     *
     * @var array<string, bool>
     */
    private array $object_methods = [];

    /**
     * The calls specialized only as calls of methods writing the properties of their object (see $object_methods):
     * a flow getting to the body otherwise than through the call leaves it as it would if it weren't specialized (see
     * TaintFlowResolution::walk())
     *
     * @var array<string, true>
     */
    private array $object_calls = [];

    /**
     * The nodes through which the flows in a call of a method leave it, to go on in the calls entering it => the nodes
     * the method's body takes its parameters and `$this` from, which the call enters (see shareThisWrites())
     *
     * @var array<string, array<string, true>>
     */
    private array $call_state = [];

    /**
     * The nodes through which what the body of a method writes to the properties of `$this` leaves its calls (see
     * ReceiverPropertyTaints::getThisExitNode()) => the nodes the body takes its parameters and `$this` from
     *
     * @var array<string, array<string, true>>
     */
    private array $this_exit_entries = [];

    /**
     * The reads of the properties of objects tracked per object (see addObjectRead()): [the node reading them through
     * the class, the nodes of the object]
     *
     * @var list<array{string, list<string>}>
     */
    private array $object_reads = [];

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

        // what a method of an object tracked per object writes to the object's properties leaves the call
        if ($storage instanceof MethodStorage
            && !$storage->is_static
            && $storage->defining_fqcln !== null
            && ReceiverPropertyTaints::isTrackedPerObject(
                $codebase->classlike_storage_provider->get($storage->defining_fqcln),
            )
        ) {
            $graph->object_methods[$function_node_id] = $storage->cased_name === '__construct';
        }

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
            if ($storage->defining_fqcln === null || $storage->defining_fqcln === '') {
                return null;
            }

            // a constructor writes the properties of the object, which a class tracked per object takes from its
            // `new` (see ReceiverPropertyTaints)
            if ($storage->cased_name === '__construct') {
                return ReceiverPropertyTaints::isTrackedPerObject(
                    $codebase->classlike_storage_provider->get($storage->defining_fqcln),
                ) ? CodeUseGraph::functionLikeNodeForStorage($storage) : null;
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
                // its return (see ArgumentsAnalyzer::getByRefParamOutNode()). What a method writes to the properties
                // of its object leaves its call into the object (see $object_methods).
                $mutation_level = ($mutation_levels[$function_node_id] ?? Capabilities::ALL)
                    & ~(Capabilities::READ_PROPS | Capabilities::READ_GLOBALS | Capabilities::WRITE_REFS);

                if (isset($this->object_methods[$function_node_id])
                    && ($mutation_level & ~Capabilities::WRITE_THIS_PROPS) === 0
                ) {
                    if ($mutation_level !== 0 || $this->object_methods[$function_node_id]) {
                        $this->object_calls[$specialization_key] = true;
                    }

                    continue;
                }

                if ($mutation_level !== 0) {
                    $this->despecialized_calls[$specialization_key] = true;
                    break;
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
     * Records that $origin_node is an object tracked per object (see ReceiverPropertyTaints) where it is constructed,
     * of the classes $classes (lowercase: its own and its parents): the search for where an object comes from stops
     * there (see getObjectOrigins())
     *
     * @param list<string> $classes
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addObjectOrigin(DataFlowNode $origin_node, array $classes): void
    {
        $this->addNode($origin_node);
        $this->object_origins[$origin_node->id] = $classes;
    }

    /**
     * Records that code the analysis doesn't see may get what the nodes $nodes hold (it is given to a function-like
     * without a body analyzed, a callable, ...): the objects they may hold escape (see getEscapedOrigins()). That
     * code may call their methods, and the function-likes it is given, on what it wants.
     *
     * @param array<string, DataFlowNode> $nodes
     * @psalm-external-mutation-free
     */
    public function addObjectEscape(array $nodes): void
    {
        foreach ($nodes as $id => $_) {
            $this->object_escapes[$id] = true;
        }
    }

    /**
     * Records the nodes $entry_ids the body of the function-like $function_id takes its parameters and `$this` from.
     * They may get, from calls the analysis doesn't see, objects other than those of the calls leading into them,
     * when $class is a class (lowercase) whose methods the body is one of, and an object of the class escapes (see
     * addObjectEscape()), or when $called_unseen: the search for where an object comes from gives up there then (see
     * getObjectOrigins()).
     *
     * @param list<string> $entry_ids
     * @psalm-external-mutation-free
     */
    public function addFunctionEntries(string $function_id, ?string $class, bool $called_unseen, array $entry_ids): void
    {
        // the body of an inherited method is analyzed again for the classes inheriting it (see InheritedMethodTaints)
        $key = strtolower($function_id) . ($class === null ? '' : ' in ' . $class);
        $entries = $this->function_entries[$key] ?? [$class, false, []];
        $entries[1] = $entries[1] || $called_unseen;

        foreach ($entry_ids as $entry_id) {
            $entries[2][$entry_id] = true;
        }

        $this->function_entries[$key] = $entries;
    }

    /**
     * Records a write to the properties of an object tracked per object, of the nodes $object_nodes: what reaches
     * $properties_node is written to the properties of the object, as an array of them under their names. Once the
     * graph is built, it goes into the objects the write may be to (see linkObjects()), from any call, unless a
     * method writes it to `$this`: it goes into them through $this_exit_node then, the exit of the calls of the
     * method (see ReceiverPropertyTaints::getThisExitNode()). The nodes $class_write_nodes write it through the class
     * (see ReceiverPropertyTaints), for every object.
     *
     * @param list<DataFlowNode> $class_write_nodes
     * @param array<string, DataFlowNode> $object_nodes
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addObjectWrite(
        DataFlowNode $properties_node,
        array $class_write_nodes,
        array $object_nodes,
        ?DataFlowNode $this_exit_node = null,
    ): void {
        $this->addNode($properties_node);
        $this->object_writes[] = [
            $properties_node->id,
            array_map(static fn(DataFlowNode $node): string => $node->id, $class_write_nodes),
            array_keys($object_nodes),
            $this_exit_node?->id,
        ];
    }

    /**
     * Records the nodes $entry_ids the body of a method takes its parameters and `$this` from, which its calls enter,
     * for $this_exit_node, the exit of what it writes to the properties of `$this` (see
     * ReceiverPropertyTaints::getThisExitNode())
     *
     * @param list<string> $entry_ids
     * @psalm-external-mutation-free
     */
    public function addThisExitEntries(DataFlowNode $this_exit_node, array $entry_ids): void
    {
        foreach ($entry_ids as $entry_id) {
            $this->this_exit_entries[$this_exit_node->id][$entry_id] = true;
        }
    }

    /**
     * Records a read of the properties of an object tracked per object, of the nodes $object_nodes: $class_read_node
     * gets them through the class (see ReceiverPropertyTaints). When the objects the read may be of are known, only
     * what isn't written to known objects comes through the class (see linkObjects()): the read gets what is written
     * to them from them.
     *
     * @param array<string, DataFlowNode> $object_nodes
     * @psalm-external-mutation-free
     */
    public function addObjectRead(DataFlowNode $class_read_node, array $object_nodes): void
    {
        $this->object_reads[] = [$class_read_node->id, array_keys($object_nodes)];
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addSource(DataFlowNode $node): void
    {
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
        } else {
            [$strings, $files] = $this->table->importTables($other->table);

            self::importRows($this->sources, $other->sources, $strings, $files);
            self::importRows($this->sinks, $other->sinks, $strings, $files);
            self::importRows($this->nodes, $other->nodes, $strings, $files);
        }

        $this->specialized_calls += $other->specialized_calls;
        $this->generator_sent_nodes += $other->generator_sent_nodes;
        $this->shared_state += $other->shared_state;
        $this->object_origins += $other->object_origins;
        $this->object_writes = [...$this->object_writes, ...$other->object_writes];
        $this->object_reads = [...$this->object_reads, ...$other->object_reads];
        $this->object_escapes += $other->object_escapes;
        $this->object_methods += $other->object_methods;

        foreach ($other->this_exit_entries as $exit_id => $entry_ids) {
            $this->this_exit_entries[$exit_id] = ($this->this_exit_entries[$exit_id] ?? []) + $entry_ids;
        }

        foreach ($other->function_entries as $key => [$class, $called_unseen, $entry_ids]) {
            $entries = $this->function_entries[$key] ?? [$class, false, []];
            $this->function_entries[$key] = [$class, $entries[1] || $called_unseen, $entries[2] + $entry_ids];
        }

        foreach ($other->generator_sends as $key => $map) {
            $this->generator_sends[$key] = ($this->generator_sends[$key] ?? []) + $map;
        }

        foreach ($other->speculative_calls as $key => $map) {
            $this->speculative_calls[$key] = ($this->speculative_calls[$key] ?? []) + $map;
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
        $progress->startPhase(Phase::TAINT_GRAPH_RESOLUTION);
        Perf\Collector::step('taint.prepare');

        // the graph is dumped in the same order whichever order the analysis of the files added it in
        ksort($this->forward_edges);
        ksort($this->specializations);

        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();

        $this->despecializeImpureCalls($codebase);

        if ($this->generator_sends || $this->object_writes || $this->object_reads) {
            $reverse = $this->getReverseEdges();

            if ($this->generator_sends) {
                $this->linkGeneratorSends($reverse);
            }

            $this->linkObjects($reverse);
            unset($reverse);
            $this->shareThisWrites();
        }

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
            $this->object_calls,
            $this->shared_state,
            $this->call_state,
            $this->table,
            Config::getInstance(),
            $project_analyzer,
            $codebase,
        );

        $this->sinks = [];
        $this->sources = [];

        $resolution->resolve($progress);

        $progress->taskDone(0);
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
     * on from it matching any call. It stops at the first such return node of each path: a generator a
     * generator yields is not linked, nor one from a function-like without a body (unknown origin).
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

        foreach ($this->generator_sends as $send_id => $generator_ids) {
            ksort($generator_ids);

            $send_node = $this->table->decode($send_id, $this->nodes[$send_id]);

            // [node id, specialization keys of the calls entered through their returns, innermost last]
            $queue = [];
            $visited = [];
            $stacks_per_node = [];
            $searched = [];

            foreach ($generator_ids as $generator_id => $_) {
                if (!isset($reaching[$generator_id])) {
                    continue;
                }

                $queue[] = [$generator_id, []];
                $visited[$generator_id . "\0"] = true;
            }

            while ($queue) {
                [$id, $calls] = array_pop($queue);
                $searched[$id] = true;

                [$unspecialized_id, $specialization_key] = self::splitSpecializedId($id);

                if (isset($this->generator_sent_nodes[$unspecialized_id])) {
                    $new_predecessors = $this->linkGeneratorSend(
                        $reverse,
                        $send_node,
                        $unspecialized_id,
                        $specialization_key,
                    );

                    foreach ($new_predecessors as $linked_id => $from_id) {
                        // reached from $linked_id with any of its call stacks: any call matches
                        if (isset($searched[$linked_id]) && !isset($visited[$from_id . "\0"])) {
                            $visited[$from_id . "\0"] = true;
                            $stacks_per_node[$from_id] = ($stacks_per_node[$from_id] ?? 0) + 1;
                            $queue[] = [$from_id, []];
                        }
                    }

                    continue;
                }

                foreach ($reverse[$id] ?? [] as $from_id => $_) {
                    // a specialization linked during the walk isn't in $reaching
                    if (!isset($reaching[$from_id]) && !isset($reaching[self::splitSpecializedId($from_id)[0]])) {
                        continue;
                    }

                    $from_calls = $calls;

                    if ($specialization_key !== null && $from_id === $unspecialized_id) {
                        // into the body of a call through its return
                        $from_calls[] = $specialization_key;

                        if (count($from_calls) > self::GENERATOR_SEND_CALL_DEPTH) {
                            // too deep (recursion): any call matches
                            $from_calls = [];
                        }
                    } elseif ($specialization_key === null
                        && str_starts_with($from_id, $id . self::SPECIALIZATION_SEPARATOR)
                    ) {
                        // out of a body through the arguments of a call: the one entered, if any
                        $from_specialization_key = substr($from_id, strlen($id . self::SPECIALIZATION_SEPARATOR));

                        if ($from_calls && end($from_calls) !== $from_specialization_key) {
                            continue;
                        }

                        array_pop($from_calls);
                    }

                    $state_key = $from_id . "\0" . implode("\0", $from_calls);

                    if (!isset($visited[$state_key])
                        && ($stacks_per_node[$from_id] ?? 0) >= self::GENERATOR_SEND_STACKS
                    ) {
                        // a new call stack at a node with too many: any call matches
                        $from_calls = [];
                        $state_key = $from_id . "\0";
                    }

                    if (isset($visited[$state_key])) {
                        continue;
                    }

                    $visited[$state_key] = true;
                    $stacks_per_node[$from_id] = ($stacks_per_node[$from_id] ?? 0) + 1;
                    $queue[] = [$from_id, $from_calls];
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
     * Links the writes to the properties of the objects tracked per object (see addObjectWrite()) to the objects they
     * may be to, and makes the reads of them (see addObjectRead()) get them from those objects, rather than through
     * the class, when it is known which objects they may be: where they are constructed (see getObjectOrigins()).
     *
     * A write to known objects still goes through the class, for the reads of objects that aren't known (that a call
     * the analysis doesn't see gives, such as those of a database), but not to a read of known objects: that one gets
     * from the class nodes the write goes into only what the other writes put there, through a node of its own (see
     * getUntrackedNode()), and what is written to the objects from them.
     *
     * Code the analysis doesn't see may hold an object that escapes (see addEscapedOrigins()): it may run the methods
     * of its class, and the function-likes it is given, on it, without anything leading from the object into them. So
     * the search for where an object comes from gives up at the parameters and `$this` of those function-likes (see
     * getUnknownEntries()): what they write isn't tracked, and what they read comes through the class. What that code
     * writes to the object itself isn't in the graph, as what it returns isn't.
     *
     * Which objects a node may hold is only known once the whole graph is built: the search goes backwards from it to
     * where the objects are constructed, as linkGeneratorSends() does for generators, without matching the calls (any
     * object the node may hold is one of those it finds).
     *
     * @param array<string, array<string, true>> $reverse see getReverseEdges()
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function linkObjects(array $reverse): void
    {
        // the graphs of the forked workers are merged in any order: keep the edges added the same
        sort($this->object_writes);
        sort($this->object_reads);

        $object_path = $this->getPath('property-assignment-' . self::OBJECT_PROPERTIES, 0);

        // what is written goes into the objects the write may be to: escaping or not, the flow is the object's
        $origins_cache = [];
        $escape_ids = $this->object_escapes;

        foreach ($this->object_writes as [$properties_id, , $object_ids, $this_exit_id]) {
            $origins = $this->getObjectOrigins($reverse, $object_ids, [], $origins_cache);

            if ($origins === null) {
                // what is written to an object that isn't known may be got by code the analysis doesn't see
                $escape_ids[$properties_id] = true;

                continue;
            }

            if ($this_exit_id !== null) {
                continue;
            }

            foreach ($origins as $origin_id) {
                $this->mergePath($properties_id, $this->nodes[$properties_id], $origin_id, $object_path);
                $reverse[$origin_id][$properties_id] = true;
            }
        }

        // An object written to one that escapes, or to one that isn't known, escapes too (code the analysis doesn't
        // see may get it from there), and so does one taken by a function-like that code may run: until no more
        // objects escape.
        $escape_visited = [];
        $escaped = [];
        $unknown_entries = [];
        $origins_cache = [];

        while ($escape_ids !== []) {
            $this->addEscapedOrigins($reverse, $escape_ids, $escape_visited, $escaped);
            $unknown_entries = $this->getUnknownEntries($escaped);
            $origins_cache = [];
            $escape_ids = [];

            foreach ($this->object_writes as [$properties_id, , $object_ids]) {
                if (!isset($escape_visited[$properties_id])
                    && !$this->areTrackedOrigins(
                        $this->getObjectOrigins($reverse, $object_ids, $unknown_entries, $origins_cache),
                        $escaped,
                    )
                ) {
                    $escape_ids[$properties_id] = true;
                }
            }
        }

        $tracked_writes = [];

        foreach ($this->object_writes as [, $class_write_ids, $object_ids]) {
            if ($this->getObjectOrigins($reverse, $object_ids, $unknown_entries, $origins_cache) !== null) {
                foreach ($class_write_ids as $class_write_id) {
                    $tracked_writes[$class_write_id] = true;
                }
            }
        }

        if ($tracked_writes === []) {
            return;
        }

        $untracked_nodes = [];

        foreach ($this->object_reads as [$class_read_id, $object_ids]) {
            if ($this->getObjectOrigins($reverse, $object_ids, $unknown_entries, $origins_cache) === null) {
                continue;
            }

            foreach ($reverse[$class_read_id] ?? [] as $from_id => $_) {
                $path = $this->forward_edges[$from_id][$class_read_id] ?? null;

                if ($path === null) {
                    continue;
                }

                $untracked_id = $this->getUntrackedNode($from_id, $reverse, $tracked_writes, $untracked_nodes);

                if ($untracked_id === $from_id) {
                    continue;
                }

                unset($this->forward_edges[$from_id][$class_read_id]);

                if ($this->forward_edges[$from_id] === []) {
                    unset($this->forward_edges[$from_id]);
                }

                $this->mergePath($untracked_id, $this->nodes[$untracked_id], $class_read_id, $path);
            }
        }
    }

    /**
     * What a method writes to the properties of `$this` through the class (see addObjectWrite()), any call of it may
     * read, while the calls writing it stay specialized (see despecializeImpureCalls()): it leaves the call writing it
     * before it gets to the class, through a node of its own, and goes on in the calls entering that call (see
     * TaintFlowResolution::walk()), as if that call weren't specialized.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function shareThisWrites(): void
    {
        foreach ($this->object_writes as [, $class_write_ids, , $this_exit_id]) {
            if ($this_exit_id === null) {
                continue;
            }

            foreach ($class_write_ids as $class_write_id) {
                $shared_id = $class_write_id . ' via calls';

                if (isset($this->call_state[$shared_id])) {
                    continue;
                }

                foreach ($this->forward_edges[$class_write_id] ?? [] as $to_id => $path) {
                    if ($path->type !== 'property-assignment') {
                        continue;
                    }

                    if (!isset($this->call_state[$shared_id])) {
                        $this->nodes[$shared_id] = $this->table->getPathVariant(
                            $class_write_id,
                            $this->nodes[$class_write_id] ?? null,
                            'calls',
                        );
                        $this->call_state[$shared_id] = $this->this_exit_entries[$this_exit_id] ?? [];
                        $this->forward_edges[$class_write_id][$shared_id] = $this->getPath('=', 0);
                    }

                    unset($this->forward_edges[$class_write_id][$to_id]);
                    $this->forward_edges[$shared_id][$to_id] = $path;
                }
            }
        }
    }

    /**
     * Whether $origins, the objects a node may hold (see getObjectOrigins()), are known and none of them escapes:
     * else what is written to them escapes too
     *
     * @param ?list<string> $origins
     * @param array<string, true> $escaped
     * @psalm-pure
     */
    private function areTrackedOrigins(?array $origins, array $escaped): bool
    {
        if ($origins === null) {
            return false;
        }

        foreach ($origins as $origin_id) {
            if (isset($escaped[$origin_id])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Adds to $escaped the objects the nodes $ids may hold (see addObjectEscape()): those constructed where the search
     * backwards from the nodes reaches (see getObjectOrigins()), without matching the calls, through the properties of
     * the objects too (what an object holds may be got through it), but not from a property of an object to that
     * object (the property doesn't hold the object, and its own value is reached through its class).
     *
     * @param array<string, array<string, true>> $reverse see getReverseEdges()
     * @param array<string, true> $ids
     * @param array<string, true> $visited
     * @param-out array<string, true> $visited
     * @param array<string, true> $escaped
     * @param-out array<string, true> $escaped
     * @psalm-external-mutation-free
     */
    private function addEscapedOrigins(array $reverse, array $ids, array &$visited, array &$escaped): void
    {
        $object_fetch = 'property-fetch-' . self::OBJECT_PROPERTIES;
        $queue = [];

        foreach ($ids as $id => $_) {
            if (!isset($visited[$id])) {
                $visited[$id] = true;
                $queue[] = $id;
            }
        }

        while ($queue) {
            $id = array_pop($queue);

            if (isset($this->object_origins[$id])) {
                $escaped[$id] = true;
            }

            foreach ($reverse[$id] ?? [] as $from_id => $_) {
                if (isset($visited[$from_id])
                    || ($this->forward_edges[$from_id][$id] ?? null)?->type === $object_fetch
                ) {
                    continue;
                }

                $visited[$from_id] = true;
                $queue[] = $from_id;
            }
        }
    }

    /**
     * The nodes the function-likes that code the analysis doesn't see may run take their parameters and `$this` from
     * (see addFunctionEntries()): those it may be given (closures, ...), and the methods of the classes of objects
     * escaping (see addEscapedOrigins()), which it may hold
     *
     * @param array<string, true> $escaped
     * @return array<string, true>
     * @psalm-mutation-free
     */
    private function getUnknownEntries(array $escaped): array
    {
        $escaped_classes = [];

        foreach ($escaped as $origin_id => $_) {
            foreach ($this->object_origins[$origin_id] as $class) {
                $escaped_classes[$class] = true;
            }
        }

        $unknown_entries = [];

        foreach ($this->function_entries as [$class, $called_unseen, $entry_ids]) {
            if ($called_unseen || ($class !== null && isset($escaped_classes[$class]))) {
                $unknown_entries += $entry_ids;
            }
        }

        return $unknown_entries;
    }

    /**
     * The nodes of the objects the nodes $object_ids may hold where they are constructed (see addObjectOrigin()), or
     * null if they may hold an object constructed elsewhere: a node nothing leads into but where an object is
     * constructed (what a call the analysis doesn't see returns, a source, ...), one of $unknown_entries (see
     * getUnknownEntries()), a property of an object (an edge of a property fetch: the object a property holds isn't
     * the object holding it), or too many nodes to search.
     *
     * @param list<string> $object_ids
     * @param array<string, array<string, true>> $reverse see getReverseEdges()
     * @param array<string, true> $unknown_entries
     * @param array<string, ?list<string>> $cache
     * @param-out array<string, ?list<string>> $cache
     * @return ?list<string>
     * @psalm-capabilities read-props|write-refs
     */
    private function getObjectOrigins(array $reverse, array $object_ids, array $unknown_entries, array &$cache): ?array
    {
        if ($object_ids === []) {
            return null;
        }

        sort($object_ids);
        $key = implode("\0", $object_ids);

        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $cache[$key] = null;
        $origins = [];
        $visited = [];

        foreach ($object_ids as $object_id) {
            $visited[$object_id] = true;
        }

        $queue = $object_ids;

        while ($queue) {
            $id = array_pop($queue);

            if (isset($this->object_origins[$id])) {
                $origins[$id] = true;

                continue;
            }

            if (!isset($reverse[$id]) || isset($unknown_entries[$id])) {
                return null;
            }

            foreach ($reverse[$id] as $from_id => $_) {
                $path = $this->forward_edges[$from_id][$id] ?? null;

                if ($path !== null && str_starts_with($path->type, 'property-fetch')) {
                    return null;
                }

                if (isset($visited[$from_id])) {
                    continue;
                }

                if (count($visited) >= self::OBJECT_ORIGIN_SEARCH_NODES) {
                    return null;
                }

                $visited[$from_id] = true;
                $queue[] = $from_id;
            }
        }

        if ($origins === []) {
            return null;
        }

        ksort($origins, SORT_STRING);

        return $cache[$key] = array_keys($origins);
    }

    /**
     * The node holding what the node $id gets but through the writes $tracked_writes to known objects (see
     * linkObjects()): $id itself if it gets none of those
     *
     * @param array<string, array<string, true>> $reverse see getReverseEdges()
     * @param array<string, true> $tracked_writes
     * @param array<string, string> $untracked_nodes
     * @param-out array<string, string> $untracked_nodes
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function getUntrackedNode(
        string $id,
        array $reverse,
        array $tracked_writes,
        array &$untracked_nodes,
    ): string {
        if (isset($untracked_nodes[$id])) {
            return $untracked_nodes[$id];
        }

        // a source has its taints whatever writes it
        if (isset($this->sources[$id]) || !isset($this->nodes[$id])) {
            return $untracked_nodes[$id] = $id;
        }

        $paths = [];
        $leaves_out = false;

        foreach ($reverse[$id] ?? [] as $from_id => $_) {
            $path = $this->forward_edges[$from_id][$id] ?? null;

            if ($path === null) {
                continue;
            }

            // the node of a path of another type from the same node (see mergePath())
            $via_position = strpos($from_id, ' via ');
            if (isset($tracked_writes[$from_id])
                || ($via_position !== false && isset($tracked_writes[substr($from_id, 0, $via_position)]))
            ) {
                $leaves_out = true;

                continue;
            }

            if (str_starts_with($id, $from_id . ' via ')) {
                $untracked_from_id = $this->getUntrackedNode($from_id, $reverse, $tracked_writes, $untracked_nodes);
                $leaves_out = $leaves_out || $untracked_from_id !== $from_id;
                $paths[$untracked_from_id] = $path;

                continue;
            }

            $paths[$from_id] = $path;
        }

        if (!$leaves_out) {
            return $untracked_nodes[$id] = $id;
        }

        $untracked_id = $id . ' via untracked';
        $this->nodes[$untracked_id] = $this->table->getPathVariant($id, $this->nodes[$id], 'untracked');

        if (isset($this->shared_state[$id])) {
            $this->shared_state[$untracked_id] = true;
        }

        foreach ($paths as $from_id => $path) {
            $this->mergePath($from_id, $this->nodes[$from_id] ?? null, $untracked_id, $path);
        }

        return $untracked_nodes[$id] = $untracked_id;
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
                    'Detected tainted ' . $codebase->custom_taints[$t],
                    $issue_location,
                    $issue_trace,
                    $path,
                ),
            };

            IssueBuffer::maybeAdd($issue);
        }
    }
}
