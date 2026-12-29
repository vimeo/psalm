<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\NodeTable;
use Psalm\Internal\DataFlow\Path;
use Psalm\Internal\Perf;
use Psalm\Progress\Progress;
use Psalm\Type\TaintKind;

use function array_combine;
use function array_fill_keys;
use function array_filter;
use function array_key_exists;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_string;
use function ksort;
use function max;
use function min;
use function pack;
use function serialize;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function unpack;

use const PHP_INT_MAX;
use const SORT_STRING;

/**
 * One resolution of a taint flow graph: finds the flows from its sources into its sinks, and reports them.
 *
 * A flow is in a state: the node it reached, the specialized call entry (see enterSpecializedCall()) whose
 * body it is walking if any (its context), and its open assignments (see getNextOpenAssignments()). The
 * resolution walks each state once, so that it stays finite and cheap:
 *
 * - The taints of a state are not part of it: they are the union of the taints of all the flows reaching it.
 *   Which edges a flow takes doesn't depend on its taints, so a state is walked again only when it gets
 *   taints it didn't have (bit-vector propagation).
 * - Within the body walk of an entry, those taints are relative to the taints of the calls entering it: a
 *   state keeps the taints of the call it doesn't remove ($state_kept) and adds its own ($state_added). For
 *   any call, the taints of a state of the walk are `($call_taints & $kept) | $added`. So a body walk is
 *   shared by every call, whatever its taints. (Those of a call having a taint hidden by its place in a string
 *   are the taints it would get back: see getPassedTaints().)
 * - Within the body walk of an entry, the open assignments are relative to those of the calls entering it
 *   too: a state knows the assignments made in the walk, and how many of those of the call it closed. A
 *   fetch observing one of those of the call goes on only for the calls whose assignment it doesn't ignore,
 *   in a filter of the entry for them (see getFilter()). So a body walk is shared by every call, whatever
 *   its open assignments.
 * - Where flows converge in many states, at a node many contexts or open assignments reach (a property, a
 *   parameter of a function called with many different arrays, ...), what is reachable from it is walked
 *   once for each innermost open assignment of the flows, relative to them, like the body of a specialized
 *   call (see enterConvergence()).
 * - Nothing is kept of a flow but its state and, to rebuild the traces of the flows reported, the state it
 *   came from (see buildTrace()).
 *
 * @internal
 */
final class TaintFlowResolution
{
    /**
     * The expression types whose assignments and fetches shouldIgnoreFetch() matches, in the order
     * applyPathType() matches a fetch against them. The assignments and fetches of array keys are those of
     * array values: the key and the value of an item are at the same level of an array, so the open
     * assignments of both are one stack (see getPathTypeEffects()).
     */
    private const FAMILIES = ['arrayvalue', 'property'];
    private const ARRAY_FAMILY = 0;
    private const PROPERTY_FAMILY = 1;

    /**
     * The class (see getClass()) of an open assignment of an array key: a fetch of an array value ignores
     * it, a fetch of an array key doesn't.
     */
    private const KEY_CLASS = 'key';

    /**
     * The key a fetch of the values of an array under any key, such as a foreach loop, fetches (see
     * getPathTypeEffects()): it takes what was assigned under any key, but not to a key (see classPassesFetch()).
     * No key of a path type is a bare '*' (see DataFlowGraph::keysMayBeEqual()).
     */
    private const VALUES_KEY = '*';

    /**
     * The class (see getAssignmentClass()) of an open assignment of the calls entering a filter not split by class
     * (see tracksClasses()), which know it only through the calls entering them: a fetch observing it in the walk
     * of a call made there goes on per fetched key (see passesFetch()).
     */
    private const DEFERRED_CLASS = '?';

    /**
     * The class (see getAssignmentClass()) of an open assignment of the calls entering a filter split by class, for
     * all of the calls whose class there is that of a key known exactly, not only by its start (see getClass() and
     * DataFlowGraph::keysMayBeEqual()): a fetch observing it goes on in the filter for the calls of the class of the
     * key it fetches, the only one passing it, or of its start (see getFilter()). A filter for each key would make
     * one for every key the arrays reaching the entry hold there, and for every key of another open assignment in
     * each of those, though the walks observing them fetch few of them.
     */
    private const EXACT_KEY_CLASS = '?:';

    /**
     * The class of an open assignment of an array value under a key not known: a fetch of an array value takes
     * it, under any key, but a fetch of an array key doesn't, as the keys of the array don't hold it.
     */
    private const UNKEYED_VALUE_CLASS = 'value';

    /**
     * The class of the open assignment a value has in the string a builtin encodes all of it in (see
     * DataFlowGraph::SERIALIZATION_PATH_TYPE): any fetch from the string takes it.
     */
    private const SERIALIZATION_CLASS = 'serialization';

    /**
     * How many of its innermost open assignments of each expression type a flow outside of any context keeps
     * at most: a loop can wrap a value further every time. Past those, a fetch of an open assignment the
     * flow forgot isn't ignored (see getNextOpenAssignments()): the flow may take taints it doesn't have
     * there, but takes all those it has.
     */
    private const MAX_OPEN_ASSIGNMENT_DEPTH = 8;

    /**
     * How many of them a flow in the walk of an entry keeps at most, counting those of the call entering it
     * it closed. Fewer: a walk is told apart in a filter for each open assignment of the calls entering it a
     * fetch observes (see getFilter()), and the deeper one the more.
     */
    private const MAX_CALL_OPEN_ASSIGNMENT_DEPTH = 4;

    /**
     * The number of open assignments of the call entering its context a flow closed (see
     * $open_assignments) when it doesn't know them anymore, and when it is in no context
     */
    private const FORGOTTEN = self::MAX_CALL_OPEN_ASSIGNMENT_DEPTH + 1;
    private const NO_CALL = -1;

    /** How flows leave the calls entering an entry (see leaveCalls()): outside of any call */
    private const LEAVE_OUTSIDE = 0;

    /** Through the call sites of an exit of the impure function-like the entry is a call of (see reachCallSites()) */
    private const LEAVE_THROUGH_CALL_SITES = 1;

    /** Into the context of each call entering the entry */
    private const LEAVE_TO_CALLERS = 2;

    /**
     * The open assignments of a flow outside of any context without any, and of the flow starting the body
     * walk of an entry (see internOpenAssignments())
     */
    private const NO_OPEN_ASSIGNMENTS = 0;
    private const CALL_OPEN_ASSIGNMENTS = 1;

    /**
     * The element slots of a flow (see $open_assignment_slots) that aren't ids of $slots: none; in the body
     * walk of a specialized call, that of the call entering it; and none in such a walk once the flow went
     * through a node the value may outlive the call in (see scopeSlot()).
     */
    private const NO_SLOT = -1;
    private const INHERITED_SLOT = -2;
    private const BLOCKED_SLOT = -3;

    /**
     * What getNextOpenAssignments() returns for an edge shouldIgnoreFetch() ignores, and for one whose
     * fetch observes an open assignment of the call entering the context
     */
    private const IGNORED = -1;
    private const OBSERVES_CALL = -2;

    /**
     * How many states a node must have for the flows reaching it in more states to be walked from it once,
     * relative to them (see enterConvergence()). Each convergence a flow goes through takes away one of the
     * CONVERGENCE_LEVELS it finds the open assignments it made before them through: fewer convergences, of
     * flows reaching a node in more states, keep more of those, at little cost.
     */
    private const CONVERGING_STATES = 12;

    /**
     * How many states a node must have for the flows reaching it in more to be widened (see
     * widenOpenAssignments()). The flows reaching a node in a body walk differ by their open assignments, whose
     * number can grow with the product of the keys and depths of the arrays they went through: recursive functions
     * putting what they return for an element back under its key, components passing arrays of options on through
     * many levels, ... Convergence (see enterConvergence()) doesn't help in a body walk the flows of a single call
     * reach, since it leaves through all the call sites. A node that holds that many states lets the flows reaching
     * it in more forget what they would only use to tell apart deeper fetches. On Psalm's own code, 1024 made
     * 14M states, most of the 20 GB its self-analysis took: past 16, a fetch takes the flows of a node whose keys
     * it would tell apart.
     */
    private const WIDENING_STATES = 16;

    /**
     * How many states a node must have for the flows reaching it in more to forget all their open assignments (see
     * forgetOpenAssignments()). Widening keeps the innermost open assignment of each expression type, and arrays
     * with many literal keys, passed by reference through functions called from many places, still make a state
     * for each key: the flows a node holds are mostly told apart by those alone.
     */
    private const FORGETTING_STATES = 256;

    /**
     * How many filters an entry has at most (see getFilter()): each fact a filter knows about the calls entering
     * it can be combined with the others, in a filter of the filter, so they grow with the product of the keys
     * fetched at each depth (a constructor of a value object reading every property of its arguments, ...). Past
     * those, a fetch observing an open assignment of the calls entering the walk doesn't ignore it: the flow may
     * take taints it doesn't have, but takes all those it has.
     */
    private const MAX_FILTERS = 64;

    /**
     * How many states the walks of the filters of a specialized call entry make before the flows of the entry converge
     * at any node reached in many states, even one that a single function-like reaches (see enterConvergence()): each
     * filter walks again everything reachable from the fetches it passes. The calls the flows came from are then found
     * once the walk is done (see getFlowsOfConvergedCalls()).
     */
    private const MAX_FILTER_STATES = 5_000;

    /**
     * The taints reportFlow() reports the most general of for a flow, dropping the others: they depend on each other,
     * so they are never told apart from a call's taints when sinks are replayed (see getSinkCallerTaints())
     */
    private const OVERLAPPING_TAINTS = TaintKind::INPUT_SSRF
        | TaintKind::INPUT_REDIRECT
        | TaintKind::INPUT_URL_COMPONENT
        | TaintKind::INPUT_URL_PATH
        | TaintKind::INPUT_SQL
        | TaintKind::INPUT_SQL_UNQUOTED;

    /**
     * Taint => those reportFlow() doesn't report for a flow it reports that taint for. A value choosing the server of a
     * URL can also inject any URL syntax in it, such as the `..` segments of its path, and SQL syntax that can break
     * out of quotes is SQL syntax outside of quotes too.
     */
    private const LESS_GENERAL_TAINTS = [
        TaintKind::INPUT_SSRF => TaintKind::INPUT_URL_COMPONENT | TaintKind::INPUT_URL_PATH,
        TaintKind::INPUT_REDIRECT => TaintKind::INPUT_URL_COMPONENT | TaintKind::INPUT_URL_PATH,
        TaintKind::INPUT_URL_COMPONENT => TaintKind::INPUT_URL_PATH,
        TaintKind::INPUT_SQL => TaintKind::INPUT_SQL_UNQUOTED,
    ];

    /**
     * The kinds of entries: specialized call entries, and convergences (see enterConvergence())
     */
    private const ENTRY_CALL = 0;
    private const ENTRY_CONVERGENCE = 1;

    /**
     * Through how many convergences a flow entering an entry finds the class of an open assignment of it made
     * before them, that a fetch in the walk of the entry observes (see getAssignmentClass()). Values go
     * through many convergences on large code bases (properties, parameters of functions called with many
     * different arrays, ...): past those, no fetch ignores the open assignment.
     */
    private const CONVERGENCE_LEVELS = 12;

    /**
     * How many facts (see addEntry()) a filter can know and still be split by the class of another open
     * assignment of the calls entering it (see tracksClasses())
     */
    private const MAX_TRACKING_FILTER_FACTS = 1;

    /**
     * How many convergences of a node know the innermost open assignments of the flows entering them at most
     * (see getConvergenceOpenAssignments()).
     *
     * 8 rather than 32: on Psalm's own code, 32 made 630k convergences, two thirds of the memory of the resolution.
     */
    private const MAX_CONVERGENCE_KEYS = 8;

    /**
     * The bits of a packed observable depth (see computeObservableDepths()) for each expression type
     */
    private const DEPTH_BITS = 8;
    private const DEPTH_MASK = (1 << self::DEPTH_BITS) - 1;

    /**
     * The taints a state of a body walk keeps of the call when it starts: all
     */
    private const ALL_TAINTS = -1;

    /**
     * Which taints of a state the trace of one of its taints follows (see buildTrace())
     */
    private const TRACE_KEPT = 1;
    private const TRACE_ADDED = 2;
    private const TRACE_ANY = 3;

    /**
     * What findReach() finds when no reach gave the taint, and when the first reach of the state did (else, the
     * index of the later reach in $later_reaches)
     */
    private const NO_REACH = -1;
    private const FIRST_REACH = -2;

    /** The ints of a later reach of a state (see $later_reaches) */
    private const LATER_REACH_SIZE = 6;

    /**
     * Node id => observable depths, packed (see computeObservableDepths()); 0 if absent
     *
     * @var array<string, int>
     */
    private array $observable_depths = [];

    /**
     * The ids of the nodes from which a flow can reach an edge adding taints: elsewhere, a flow without
     * taints can't report anything
     *
     * @var array<string, true>
     */
    private array $taint_adding_reachable = [];

    /**
     * File path => whether the flows from its nodes are not followed (see isWalkedFrom())
     *
     * @var array<string, bool>
     */
    private array $unwalked_files = [];

    /**
     * The nodes with edges in $walk_edges that the flows from are not followed (see isWalkedFrom())
     *
     * @var array<string, true>
     */
    private array $unwalked_nodes = [];

    /**
     * The nodes with edges in $walk_edges of what a specialized call gives a function-like, whose flows enter its body
     * too: a `@psalm-flow` from a parameter says where it goes besides what the body does with it
     *
     * @var array<string, true>
     */
    private array $entering_nodes = [];

    /**
     * Node id => row, for the nodes not registered in the graph (see getRow())
     *
     * @var array<string, string|DataFlowNode|null>
     */
    private array $derived_nodes = [];

    /**
     * Sink id => the taints of the sink
     *
     * @var array<string, int>
     */
    private array $sink_taints = [];

    /** The taints of user input (Codebase::getInputTaints()) */
    private readonly int $input_taints;

    /** The taints of user input with their shadows (see TaintShadows) */
    private readonly int $input_taints_and_shadows;

    /** @var array<string, int> */
    private array $path_type_ids = [];

    /** @var list<string> */
    private array $path_types = [];

    /**
     * Path type => [
     *     expression type whose innermost open assignment decides whether to ignore it, or -1,
     *     what the key of that assignment must be not to ignore it, or null if any key but '' ignores it,
     *     expression type whose innermost open assignment it closes, or -1,
     *     expression type whose open assignments it adds to, or -1,
     *     the foreach loop whose element values it fetches, or that it assigns under the key of the element
     *     (see getForeachMarker() in ForeachAnalyzer), or null,
     *     whether it fetches them,
     * ]
     *
     * @var list<array{-1|0|1, ?string, -1|0|1, -1|0|1, ?string, bool}>
     */
    private array $path_type_effects = [];

    /**
     * Path type => what its edges give back to a flow of user input (see DataFlowGraph::DECODED_TAINTS)
     *
     * @var array<int, int>
     */
    private array $decoded_taints = [];

    /**
     * The path types converting to a scalar a value that may be an array (see
     * TaintFlowGraph::ARRAY_CONVERSION_SUFFIX)
     *
     * @var array<int, true>
     */
    private array $array_conversion_path_types = [];

    /**
     * The path types of the edges to what an array becomes once its value under a key is replaced (see
     * getNextOpenAssignments() and addOverwrite())
     *
     * @var array<int, true>
     */
    private array $overwrite_path_types = [];

    /**
     * The path types that observe, close and add no open assignment: a flow keeps its own through them
     *
     * @var array<int, true>
     */
    private array $neutral_path_types = [];

    /**
     * Open assignments => key (see internOpenAssignments())
     *
     * @var array<string, int>
     */
    private array $open_assignment_ids = [];

    /**
     * Open assignments key => [
     *     for each expression type, the open assignments the flow made from the outermost to the innermost,
     *     as path type ids, or as minus the depth of one of the call entering its context it put back (see
     *     applyPathType()),
     *     for each expression type, how many of those of the call entering its context it closed, FORGOTTEN
     *     if it doesn't know, or NO_CALL outside of any context,
     * ]
     *
     * @var list<array{array{list<int>, list<int>}, array{int, int}}>
     */
    private array $open_assignments = [];

    /**
     * Open assignments key => the element slot of the flows: the element of the array a foreach loop iterates
     * over whose value they went through, as an id of $slots, so that an assignment in the body of the loop
     * under the key of the element (see applyPathType()) puts their open assignments back as they were in the
     * array; or NO_SLOT, INHERITED_SLOT or BLOCKED_SLOT.
     *
     * @var list<int>
     */
    private array $open_assignment_slots = [];

    /**
     * The keys of the open assignments that hold none, made or of the call entering their context: truncating (see
     * truncateOpenAssignments()), widening and forgetting them does nothing
     *
     * @var array<int, true>
     */
    private array $empty_open_assignments = [];

    /**
     * The made open assignments of an expression type of $open_assignments, by their ids joined with commas
     *
     * @var array<string, list<int>>
     */
    private array $open_assignment_lists = [];

    /**
     * The made open assignments of $open_assignments, by the keys of their lists in $open_assignment_lists
     *
     * @var array<string, array{list<int>, list<int>}>
     */
    private array $open_assignment_made_pairs = [];

    /**
     * The closed counts of $open_assignments, by their values
     *
     * @var array<string, array{int, int}>
     */
    private array $open_assignment_closed_pairs = [];

    /**
     * Slot id => [the marker of the foreach loop, the open assignment of the element the value fetch of the
     * loop closed, as a path type id]
     *
     * @var list<array{string, int}>
     */
    private array $slots = [];

    /** @var array<string, int> */
    private array $slot_ids = [];

    /**
     * Foreach loop marker => [path of its file, start and end of its function (or of the loop outside of
     * any), start and end of the loop, start of its body]
     *
     * @var array<string, array{string, int, int, int, int, int}>
     */
    private array $foreach_markers = [];

    /**
     * Open assignments key and path type, packed (see packKey()) => the open assignments after taking an edge of
     * that type, IGNORED or OBSERVES_CALL. Like the tables of open assignments below, it holds a few entries per open
     * assignments key: an array for each took several times the memory.
     *
     * @var array<int, int>
     */
    private array $open_assignment_transitions = [];

    /**
     * Open assignments key of a call and open assignments key of a flow of its body walk, packed (see packKey()) =>
     * the open assignments of that flow in the context of the call
     *
     * @var array<int, int>
     */
    private array $open_assignment_compositions = [];

    /**
     * Open assignments key and packed observable depths, packed (see packKey()) => the open assignments a fetch can
     * observe
     *
     * @var array<int, int>
     */
    private array $open_assignment_truncations = [];

    /**
     * Open assignments key => the open assignments widened (see widenOpenAssignments())
     *
     * @var array<int, int>
     */
    private array $open_assignment_widenings = [];

    /**
     * Open assignments key => the open assignments a convergence starts with (see getConvergenceOpenAssignments())
     *
     * @var array<int, int>
     */
    private array $convergence_starts = [];

    /**
     * Open assignments key => the open assignments forgotten (see forgetOpenAssignments())
     *
     * @var array<int, int>
     */
    private array $open_assignment_forgettings = [];

    /*
     * The states, as parallel lists indexed by state id
     */

    /**
     * Node id => key of the state (see $state_keys) ^ (context + 1) => state. PHP hashes an int key by its low bits:
     * without the context in them, all the states with the same open assignments would collide.
     *
     * @var array<string, array<int, int>>
     */
    private array $state_ids = [];

    /** @var list<string> */
    private array $state_nodes = [];

    /**
     * The key of the state: (the entry whose body the flow is in, or -1 outside of any, + 1) << 32 |
     * its open assignments
     *
     * @var list<int>
     */
    private array $state_keys = [];

    /**
     * The taints of the call entering the context the flows reaching the state keep (0 outside of any)
     *
     * @var list<int>
     */
    private array $state_kept = [];

    /**
     * The taints the flows reaching the state add (outside of any context, all of their taints)
     *
     * @var list<int>
     */
    private array $state_added = [];

    /*
     * How each state was reached first (see buildTrace()): the state it came from (-1 for a taint source),
     * the calls of the state it came from it left (a caller link, see getLink()), the type of the edge it
     * took (-1 for none: the state takes the place of the one it came from in the trace), and when (a
     * sequence number shared with $later_reaches).
     */

    /**
     * (predecessor + 1) << 32 | sequence number: as two lists, they took a twentieth of the memory of the resolution
     *
     * @var list<int>
     */
    private array $state_firsts = [];

    /** @var array<int, int> */
    private array $state_links = [];

    /** @var list<int> */
    private array $state_path_types = [];

    /**
     * State => how the flows that gave it more taints reached it, LATER_REACH_SIZE ints each, in order: predecessor,
     * caller link, path type, sequence number, kept taints added and added taints added (see getReach()). As a
     * list of arrays per state, they took a sixth of the memory of the resolution.
     *
     * @var array<int, non-empty-list<int>>
     */
    private array $later_reaches = [];

    /**
     * The clock of the resolution: it ticks whenever a state is reached, and whenever an entry gets its first caller
     * or a caller giving it a taint first, which is all a trace's walk back reads that changes during the walk. A
     * flow is reported once the walk is done, as it was when it reached its sink (see reportFlows()).
     */
    private int $sequence = 0;

    /**
     * For the walks back reportFlows() makes to find the origin of a flow, position in a walk where it just left a
     * body walk or went into one (where the walks from many flows meet), packed in an int (see getTracePosition())
     * => the origin the rest of the walk found. The walks are made in the order of the times they are made for,
     * and only once the walk is done, so an origin holds for the walks made later, until the time in
     * $trace_origin_untils if any, and unless one of them already jumped to one of the states in
     * $trace_origin_jumps the rest of the walk jumped to. At most one entry per position, freed once reported.
     *
     * @var array<int, string>
     */
    private array $trace_origins = [];

    /**
     * Position => the states the rest of the walk jumped to, as a set of $trace_jump_sets
     *
     * @var array<int, int>
     */
    private array $trace_origin_jumps = [];

    /**
     * Sets of states, interned: id => a state of it, shifted 32 bits up, above the id of the set of the others. 0 is
     * the empty set. The positions of a walk back share them: each has the states of the next one, and those the
     * walk jumped to in between (see keepTraceOrigins()).
     *
     * @var non-empty-list<int>
     */
    private array $trace_jump_sets = [0];

    /** @var array<int, int> */
    private array $trace_origin_untils = [];

    /**
     * The times before which the decisions the current walk back made that depend on the time it is made for hold
     * (see findReachAt())
     *
     * @var list<int>
     */
    private array $trace_untils = [];

    /**
     * The positions of the current walk back to an origin where many walks meet (see $trace_origins), with the
     * number of states it had jumped to and of decisions it had made then (see $trace_jumps and $trace_untils)
     *
     * @var list<array{int, int<0, max>, int<0, max>}>
     */
    private array $trace_positions = [];

    /**
     * The states the current walk back to an origin jumped to, in order
     *
     * @var list<int>
     */
    private array $trace_jumps = [];

    /**
     * The context a walk back is in and the stack of calls of it (see $call_stacks) at a position (see
     * getTracePosition()), packed in an int => their id
     *
     * @var array<int, int>
     */
    private array $trace_frames = [];

    /**
     * The stacks of calls a walk back is in (see buildTrace()), interned: id => the innermost call, shifted 32 bits
     * up, above the id of the stack of the calls around it. 0 is the empty stack. A walk pushes the calls of a caller
     * link at once, and pops them one by one; as arrays, each push copied the stack, and each position (see
     * getTracePosition()) made a string of it. There are as many as stacks the caller links make, freed once
     * reported.
     *
     * @var non-empty-list<int>
     */
    private array $call_stacks = [-1 << 32];

    /**
     * Call and id of a stack, packed (see packKey()) => the id of the stack with that call on top of it
     *
     * @var array<int, int>
     */
    private array $call_stack_ids = [];

    /**
     * Id of a stack => caller link => the id of the stack with the calls of the link on top of it
     *
     * @var array<int, array<int, int>>
     */
    private array $call_stack_pushes = [];

    /**
     * State whose first reach came from a link of a chain (see getChainLast()) => the last link of that chain. At
     * most one entry per state the walks back went through, freed once reported.
     *
     * @var array<int, int>
     */
    private array $chain_lasts = [];

    /**
     * State in $chain_lasts => the taints a trace following them as added ones still follows as such past its chain
     * (see buildTrace()), if not all
     *
     * @var array<int, int>
     */
    private array $chain_added = [];

    /**
     * The flows into a sink the walk reached, to report once it is done (see reportFlows()): list of [sink id,
     * state the flow enters it from, caller link, taints, time it reached the sink at]
     *
     * @var list<array{string, int, int, int, int}>
     */
    private array $flows = [];

    /**
     * The sinks of entries to apply to the calls entering them (see addSink()), in order: list of [entry, sink id,
     * state, caller link, kept taints to replay for the calls standing for others, for every call, added taints]
     *
     * @var list<array{int, string, int, int, int, int, int}>
     */
    private array $sink_replays = [];

    /** @var list<int> */
    private array $queue = [];

    /** @var array<int, true> */
    private array $queued = [];

    /*
     * Specialized call entries, see enterSpecializedCall()
     */

    /**
     * The open assignments the walk of a convergence starts with << 32 | the number of its node (see $node_numbers),
     * or the node id of a specialized call entry . ' ' . open assignments . ' ' . hidden shadows => entry. An int
     * key is hashed by its low bits: those of the node tell apart the convergences of a few open assignments.
     *
     * @var array<int|string, int>
     */
    private array $entry_ids = [];

    /**
     * Node id of a convergence => its number in $entry_ids
     *
     * @var array<string, int>
     */
    private array $node_numbers = [];

    /**
     * Entry => the node entered
     *
     * @var list<string>
     */
    private array $entry_nodes = [];

    /**
     * Specialized call entry, not a filter of one => the function-like whose body it enters, or the node entered:
     * the entries of the parameters of one function-like walk the same nodes of its body, which each call has its
     * own of
     *
     * @var array<int, string>
     */
    private array $entry_functions = [];

    /**
     * Specialized call entry, not a filter of one => true if the function-like whose body it enters is impure (see
     * $impure_functions)
     *
     * @var array<int, true>
     */
    private array $impure_entries = [];

    /**
     * Entry => what it is: ENTRY_CALL or ENTRY_CONVERGENCE
     *
     * @var list<self::ENTRY_*>
     */
    private array $entry_kinds = [];

    /**
     * Entry => what it knows of the open assignments of the calls entering it, if it is a filter of another
     * (see getFilter() and dependOnClass()): position (see getPosition()) =>
     * [the class of the open assignment there (see getAssignmentClass()) if known, the keys whose fetches
     * don't ignore it => true]
     *
     * @var array<int, array<int, array{?string, array<string, true>}>>
     */
    private array $entry_facts = [];

    /**
     * Entry => expression type . ' ' . depth . ' ' . fetched key => [the filter of the entry for the calls
     * whose open assignment there a fetch of that key doesn't ignore (see getFilter()), expression type, depth,
     * fetched key]
     *
     * @var array<int, array<string, array{int, int, int, string}>>
     */
    private array $entry_filters = [];

    /**
     * Base entry and facts => the filter knowing them (see addEntry())
     *
     * @var array<string, int>
     */
    private array $filter_ids = [];

    /**
     * Entry => condition (see getConditionFilter()) => [the filter of the entry for the calls meeting it, how many of
     * their open assignments of each expression type the flows closed before it, whether it is that they are anywhere
     * in an array, or null for that a conversion of an array doesn't drop them]
     *
     * @var array<int, array<string, array{int, array{int, int}, ?bool}>>
     */
    private array $entry_condition_filters = [];

    /**
     * Entry => position (see getPosition()) => class => the filter of the entry for the calls whose open
     * assignment there is of that class (see dependOnClass())
     *
     * @var array<int, array<int, array<string, int>>>
     */
    private array $entry_class_filters = [];

    /**
     * Entry => position (see getPosition()) => the states of its walk that depend on the class of the open
     * assignment there of the calls entering it => true: they go on in each of those filters
     *
     * @var array<int, array<int, array<int, true>>>
     */
    private array $entry_class_dependents = [];

    /**
     * Entry => position (see getPosition()) => through how many convergences the calls entering it that don't
     * know their class of open assignment there find it (see dependOnClass())
     *
     * @var array<int, array<int, int>>
     */
    private array $entry_class_levels = [];

    /**
     * Node id => the function-likes of some of the specialized call entries whose walks reached it (see
     * $entry_functions) => true: a node the walks of the entries of several reach is shared by them, like a
     * property (see enterConvergence())
     *
     * @var array<string, array<string, true>>
     */
    private array $call_entries_reaching = [];

    /**
     * Node id => the open assignments the convergences of that node start with (see
     * getConvergenceOpenAssignments()) => true
     *
     * @var array<string, array<int, true>>
     */
    private array $convergence_open_assignments = [];

    /**
     * Entry => the root state of its walk, whose context it is (see getEntry()), or null for a filter
     *
     * @var array<int, ?int>
     */
    private array $entry_roots = [];

    /**
     * Entry => the entry it is a filter of, or itself
     *
     * @var list<int>
     */
    private array $entry_bases = [];

    /**
     * Specialized call entry that isn't a filter => how many states the walks of its filters made
     *
     * @var array<int, int>
     */
    private array $filter_state_counts = [];

    /**
     * Convergence the flows of a call only entered for being past MAX_FILTER_STATES, or one only its flows entered from
     * there => the function-like called: the nodes its walk reaches are still reached by that call (see isShared())
     *
     * @var array<int, string>
     */
    private array $converged_functions = [];

    /**
     * Entry past MAX_FILTER_STATES => the nodes a flow can go from to an exit of the function-like it enters
     *
     * @var array<int, array<string, true>>
     */
    private array $nodes_leading_to_exits = [];

    /**
     * Node id => the nodes with an edge to it in $walk_edges, once an entry is past MAX_FILTER_STATES
     *
     * @var array<string, string|list<string>>
     */
    private array $reverse_edges = [];

    /**
     * Entry that isn't a filter => the shadows (see TaintShadows) the calls entering it may have, but not their taints
     * (see getHiddenShadows() and getPassedTaints())
     *
     * @var array<int, int>
     */
    private array $entry_hidden = [];

    /**
     * Entry => condition => whether its calls meet it, if it is a filter for that (see getConditionFilter()): these
     * tell it apart from the filters with the same facts (see addEntry())
     *
     * @var array<int, array<string, bool>>
     */
    private array $entry_conditions = [];

    /**
     * Unspecialized node entered by a specialized call => exit node id => whether the exit is one of the
     * function-like of the node entered (see isExitOfEntered())
     *
     * @var array<string, array<string, bool>>
     */
    private array $exits_of_entered = [];

    /*
     * Most entries are convergences entered by a few flows: what they have of their own is kept in lists indexed
     * by entry, filled in order, and in strings of packed ints, rather than in an array per entry. What few entries
     * have (facts, filters, conversions, exits, sinks, hidden shadows) is only set for those.
     */

    /**
     * Entry => the taints of the flows entering it (see getUnionTaints()), or null before any did
     *
     * @var array<int, ?int>
     */
    private array $entry_taints = [];

    /**
     * Entry => the flows entering it that gave it some taints first, which traces go back to (see buildTrace()),
     * in order: the state of the flow, those taints and when (see $sequence), packed as three signed 64-bit ints
     * for each of them in turn. A few flows give an entry all its taints: keyed by taint, it took millions of
     * entries.
     *
     * @var array<int, string>
     */
    private array $entry_taint_callers = [];

    /**
     * Entry => when it got its first caller (see $sequence), or null before it did
     *
     * @var array<int, ?int>
     */
    private array $entry_first_caller_times = [];

    /**
     * Entry => its first caller, or null before it got one
     *
     * @var array<int, ?int>
     */
    private array $entry_first_callers = [];

    /**
     * Entry => the states of its walk that left the calls entering it (see leaveCalls()) => the node they left
     * them at, their open assignments outside of any call, and how they left them (self::LEAVE_*)
     *
     * @var array<int, array<int, array{string, int, self::LEAVE_*}>>
     */
    private array $entry_leaving_states = [];

    /**
     * Entry => the contexts flows leaving the calls entering it go on in (see getLeavingContext()) => the first of
     * those calls made in it, which traces go back through, or -1 outside of any call
     *
     * @var array<int, array<int, int>>
     */
    private array $entry_caller_contexts = [];

    /**
     * Entry => the specialization key of a call site entering it => the taints the calls through that site pass to
     * it (see reachCallSites())
     *
     * @var array<int, array<string, int>>
     */
    private array $entry_site_taints = [];

    /**
     * Node id => whether it is the node of a property or of a global variable (see DataFlowNode::isPropertyOrGlobal())
     *
     * @var array<string, bool>
     */
    private array $properties_and_globals = [];

    /**
     * Entry => how many filters were made for it (see MAX_FILTERS)
     *
     * @var array<int, int>
     */
    private array $entry_filter_counts = [];

    /**
     * Entry => the flows of its walk entering another entry: the state and that entry, packed as two unsigned
     * 32-bit ints for each of them in turn. A nested array per state took a third of the memory of the
     * resolution on large code bases.
     *
     * @var array<int, string>
     */
    private array $entry_taint_dependents = [];

    /**
     * Entry << 32 | (the state of the specialized node entered by a call entering it ^ entry), whose low bits, which
     * an int key is hashed by, tell apart the callers of an entry and the filters a caller enters => the id of the
     * specialization key of the call (see $specialization_keys) shifted 8 bits up, above how many times the call
     * had got more taints (see $later_reaches) when it last entered it (fewer than 256: each gives it a taint it
     * didn't have)
     *
     * @var array<int, int>
     */
    private array $entry_callers = [];

    /**
     * Entry => the states of the calls entering it (see $entry_callers), in the order they first did, packed as
     * unsigned 32-bit ints
     *
     * @var array<int, string>
     */
    private array $entry_caller_states = [];

    /**
     * The specialization keys of the calls entering entries, by id: 0 for a convergence
     *
     * @var non-empty-list<?string>
     */
    private array $specialization_keys = [null];

    /** @var array<string, int> */
    private array $specialization_key_ids = [];

    /**
     * Entry => the copies of calls entering it as such (see addEntryCaller()) => how many times they had got
     * more taints when they last did, shifted 16 bits up, above the positions they were copied for (see
     * getPositionBit())
     *
     * @var array<int, array<int, int>>
     */
    private array $entry_copy_versions = [];

    /**
     * State of a call => the states of its copies (see copyToFilter()) => true
     *
     * @var array<int, array<int, true>>
     */
    private array $state_copies = [];

    /**
     * State of a copy of a call into a filter of its context (see copyToFilter()) that no other flow reached
     * => the positions of the open assignments of the calls entering that context it was copied for, as a bit
     * set (see getPositionBit())
     *
     * @var array<int, int>
     */
    private array $copy_positions = [];

    /**
     * The bit of the position a call is being copied for (see copyToFilter()), or 0
     */
    private int $copied_position = 0;

    /**
     * Entry => exit node id and open assignments => [exit node id, open assignments, kept, added, how
     * each of them was reached: list of [state, kept, added]]
     *
     * @var array<int, array<string, array{string, int, int, int, list<array{int, int, int}>}>>
     */
    private array $entry_exits = [];

    /**
     * Entry => sink id and predecessor node id => [sink id, kept, added, how each of them was reached:
     * list of [state, caller link, kept, added]]
     *
     * @var array<int, array<string, array{string, int, int, list<array{int, int, int, int}>}>>
     */
    private array $entry_sinks = [];

    /**
     * Entry => source id => taint => the call outside any context with that source that stands for the calls with
     * it when the sinks of the entry are replayed (see getSinkCallerTaints())
     *
     * @var array<int, array<string, array<int, int>>>
     */
    private array $entry_sink_origins = [];

    /**
     * Entry => call => the taints for which it stands for the calls with its source (see getSinkCallerTaints())
     *
     * @var array<int, array<int, int>>
     */
    private array $entry_sink_callers = [];

    /**
     * Entry => call outside any context => the taints looked at so far (see getSinkCallerTaints())
     *
     * @var array<int, array<int, int>>
     */
    private array $entry_sink_caller_taints = [];

    /**
     * Entry => call outside any context => its order among those, as they enter the entry
     *
     * @var array<int, array<int, int>>
     */
    private array $entry_sink_ranks = [];

    /**
     * Entry => sink key => the sinks replayed through every call: those whose walk adds taints, or that
     * OVERLAPPING_TAINTS apply to (see addSink())
     *
     * @var array<int, array<string, true>>
     */
    private array $entry_unshared_sinks = [];

    /**
     * Caller links: the state of the outermost call a trace returns to, shifted 32 bits up, above the link of the
     * calls inside it (0 for none): see buildTrace()
     *
     * @var non-empty-list<int>
     */
    private array $links = [-1 << 32];

    /** @var array<int, int> */
    private array $link_ids = [];

    /**
     * Sink id => predecessor state . ' ' . caller link => taints already looked at
     *
     * @var array<string, array<string, int>>
     */
    private array $reported_pointers = [];

    /**
     * Sink id => predecessor id => origin id => taints already reported for that flow, the same for all the classes
     * using a trait or inheriting a method (see TaintFlowGraph::getReportedId())
     *
     * @var array<string, array<string, array<string, int>>>
     */
    private array $reported_flows = [];

    /**
     * Node => node an edge of it leads to past a chain of pass-through nodes (see contractPassThroughNodes()) => the
     * first node of the chain; or the first node of its only chain, whose end is in $skipped_chain_ends: most nodes
     * skip one chain, and an array for each would take tens of MB
     *
     * @var array<string, string|array<string, string>>
     */
    private array $skipped_chains = [];

    /**
     * First node of a chain of pass-through nodes in $skipped_chains => the node the chain leads to
     *
     * @var array<string, string>
     */
    private array $skipped_chain_ends = [];

    /**
     * Pass-through node (see isPassThroughNode()) => the node its edge leads to
     *
     * @var array<string, string>
     */
    private array $pass_through_next = [];

    /**
     * The edges the walk takes (see walkEdges()): node => the node its edge leads to if it has one edge, whose path is
     * in $single_edge_paths, or else node => node an edge leads to => path. Most nodes have a single edge: an array for
     * each would take a large part of the memory of the walk.
     *
     * @var array<string, string|array<string, Path>>
     */
    private array $walk_edges = [];

    /**
     * @var array<string, Path>
     */
    private array $single_edge_paths = [];

    /**
     * Pass-through node => the path type id of its edge
     *
     * @var array<string, int>
     */
    private array $pass_through_path_types = [];

    /**
     * @param array<string, array<string, Path>> $forward_edges
     * @param array<string, string|DataFlowNode> $nodes rows of $table
     * @param array<string, string|DataFlowNode> $sources rows of $table
     * @param array<string, string|DataFlowNode> $sinks rows of $table
     * @param array<string, array<string, string>> $specializations
     * @param array<string, true> $specialized_calls
     * @param array<string, true> $despecialized_calls
     * @param array<string, true> $impure_functions the function-likes whose calls are despecialized for not being
     *                                              pure (see TaintFlowGraph::despecializeImpureCalls()): what one
     *                                              call leaves in a property or a global variable, another call can
     *                                              read
     * @param array<string, true> $shared_state see TaintFlowGraph::addSharedState()
     * @param array<string, list<string>> $closures see TaintFlowGraph::addClosure()
     * @param array<string, string|non-empty-list<string>> $specialization_links node id => the nodes linked to it by
     *                                                                         a specialization, either way (see
     *                                                                         linkSpecializations())
     * @psalm-capabilities read-props
     */
    public function __construct(
        private readonly TaintFlowGraph $graph,
        private array $forward_edges,
        private readonly array $nodes,
        private readonly array $sources,
        private readonly array $sinks,
        private array $specializations,
        private readonly array $specialized_calls,
        private readonly array $despecialized_calls,
        private readonly array $impure_functions,
        private readonly array $shared_state,
        private readonly array $closures,
        private readonly array $specialization_links,
        private readonly NodeTable $table,
        private readonly Config $config,
        private readonly ProjectAnalyzer $project_analyzer,
        private readonly Codebase $codebase,
    ) {
        // NO_OPEN_ASSIGNMENTS and CALL_OPEN_ASSIGNMENTS
        $this->internOpenAssignments([[], []], [self::NO_CALL, self::NO_CALL]);
        $this->internOpenAssignments([[], []], [0, 0], self::INHERITED_SLOT);

        // a shadow isn't a taint a sink takes (see TaintShadows)
        foreach ($sinks as $id => $row) {
            $this->sink_taints[$id] = $table->getTaints($row) & ~TaintShadows::INTERNAL;
        }

        $this->input_taints = $codebase->getInputTaints();
        $this->input_taints_and_shadows = $this->input_taints | TaintShadows::of($this->input_taints);
    }

    public function resolve(Progress $progress): void
    {
        $sink_reachable = $this->prepareGraph();

        $sources = $this->sources;
        ksort($sources);

        foreach ($sources as $id => $source) {
            $source_taints = $this->table->getTaints($source);

            if (!isset($sink_reachable[$id]) || $source_taints === 0) {
                continue;
            }

            $source_taints |= TaintShadows::of($source_taints);

            $open_assignments = self::NO_OPEN_ASSIGNMENTS;

            foreach ($source instanceof DataFlowNode ? $source->path_types : [] as $path_type) {
                $next = $this->getNextOpenAssignments($open_assignments, $this->getPathTypeId($path_type));

                if ($next >= 0) {
                    $open_assignments = $next;
                }
            }

            $this->reach($id, -1, $open_assignments, 0, $source_taints, -1, -1);
        }

        unset($sink_reachable);

        $this->contractPassThroughNodes();

        foreach ($this->forward_edges as $from_id => $destinations) {
            if (count($destinations) === 1) {
                $to_id = array_key_first($destinations);
                $this->walk_edges[$from_id] = $to_id;
                $this->single_edge_paths[$from_id] = $destinations[$to_id];
            } else {
                $this->walk_edges[$from_id] = $destinations;
            }

            $row = $this->getRow($from_id);

            if ($row !== null && !$this->isWalkedFrom($row)) {
                $this->unwalked_nodes[$from_id] = true;
            }

            if ($row !== null && str_contains($from_id, TaintFlowGraph::SPECIALIZATION_SEPARATOR)) {
                $unspecialized_id = $this->table->getUnspecializedId($from_id, $row);

                if ($unspecialized_id !== null
                    && isset($this->forward_edges[$unspecialized_id])
                    && DataFlowNode::isGivenToBody($unspecialized_id)
                ) {
                    $this->entering_nodes[$from_id] = true;
                }
            }
        }

        $this->forward_edges = [];

        // Each round walks the states reached, or given more taints, in the previous one. The states are
        // finitely many: there is an entry per unspecialized node entered and per convergence, a filter per
        // open assignment and fetched key or class (see getFilter() and dependOnClass()), and finitely many
        // open assignments a flow knows (see MAX_OPEN_ASSIGNMENT_DEPTH). Taints only grow. So the resolution
        // reaches a fixed point.
        while ($this->queue) {
            $queue = $this->queue;
            $this->queue = [];

            foreach ($queue as $state) {
                unset($this->queued[$state]);
                $this->walk($state);
            }

            $progress->taskDone(0);

            if (Perf\Collector::$enabled) {
                Perf\Collector::taintRound();
            }
        }

        // the walks back to the origins of the flows (see buildTrace()) only need the states, how they were reached,
        // and the calls entering the entries first or with new taints: the rest goes before they make theirs
        $this->walk_edges = [];
        $this->single_edge_paths = [];
        $this->observable_depths = [];
        $this->taint_adding_reachable = [];
        $this->state_ids = [];
        $this->state_copies = [];
        $this->entry_ids = [];
        $this->node_numbers = [];
        $this->entry_facts = [];
        $this->entry_callers = [];
        $this->entry_copy_versions = [];
        $this->entry_sink_callers = [];
        $this->entry_exits = [];
        $this->entry_filters = [];
        $this->entry_class_filters = [];
        $this->entry_class_dependents = [];
        $this->entry_site_taints = [];
        $this->entry_leaving_states = [];
        $this->entry_caller_contexts = [];
        $this->open_assignments = [];
        $this->open_assignment_lists = [];
        $this->open_assignment_made_pairs = [];
        $this->open_assignment_closed_pairs = [];
        $this->convergence_open_assignments = [];
        $this->reported_pointers = [];
        $this->converged_functions = [];
        $this->nodes_leading_to_exits = [];
        $this->reverse_edges = [];
        $this->unwalked_nodes = [];
        $this->entering_nodes = [];
        $this->copy_positions = [];
        $this->filter_ids = [];
        $this->entry_conditions = [];
        $this->entry_condition_filters = [];
        $this->entry_unshared_sinks = [];
        $this->entry_sink_origins = [];
        $this->entry_sink_caller_taints = [];
        $this->entry_sink_ranks = [];
        $this->open_assignment_ids = [];
        $this->open_assignment_slots = [];
        $this->open_assignment_transitions = [];
        $this->open_assignment_compositions = [];
        $this->open_assignment_truncations = [];
        $this->open_assignment_widenings = [];
        $this->open_assignment_forgettings = [];
        $this->empty_open_assignments = [];
        $this->convergence_starts = [];

        $bounded = array_filter(
            $this->filter_state_counts,
            static fn(int $count): bool => $count > self::MAX_FILTER_STATES,
        );

        if ($bounded === []) {
            // only getFlowsOfConvergedCalls() needs them
            $this->entry_caller_states = [];
            $this->entry_taint_dependents = [];
            $this->entry_sinks = [];
            $this->link_ids = [];
            $this->call_entries_reaching = [];
        }

        $this->reportFlows($bounded);
    }

    /**
     * Restricts the resolution to the nodes between a source and a sink, and computes what it needs to
     * know of the graph beforehand.
     *
     * @return array<string, true> the nodes a source reaches and from which a sink is reachable
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function prepareGraph(): array
    {
        // Both searches treat specialization links as bidirectional so that a node whose specialized or
        // de-specialized form is reached is itself kept (the resolution walk maps freely between the two).
        // The first one runs forwards from the sources.
        $source_reachable = [];
        $queue = [];

        foreach ($this->sources as $id => $_) {
            $source_reachable[$id] = true;
            $queue[] = $id;
        }

        /** @var array<string, string|list<string>> $reverse the edges between the nodes a source reaches */
        $reverse = [];

        while ($queue) {
            $id = array_pop($queue);

            foreach ($this->forward_edges[$id] ?? [] as $to_id => $_) {
                // A single predecessor needs no array. Promote it only when a second edge arrives.
                if (!isset($reverse[$to_id])) {
                    $reverse[$to_id] = $id;
                } elseif (is_array($reverse[$to_id])) {
                    $reverse[$to_id][] = $id;
                } else {
                    $reverse[$to_id] = [$reverse[$to_id], $id];
                }

                if (!isset($source_reachable[$to_id])) {
                    $source_reachable[$to_id] = true;
                    $queue[] = $to_id;
                }
            }

            foreach ((array) ($this->specialization_links[$id] ?? []) as $linked_id) {
                if (!isset($source_reachable[$linked_id])) {
                    $source_reachable[$linked_id] = true;
                    $queue[] = $linked_id;
                }
            }
        }

        // The second one runs backwards from the sinks found, over the edges the first one took.
        $sink_reachable = [];

        foreach ($this->sinks as $id => $_) {
            if (isset($source_reachable[$id])) {
                $sink_reachable[$id] = true;
                $queue[] = $id;
            }
        }

        unset($source_reachable);

        while ($queue) {
            $id = array_pop($queue);

            foreach ((array) ($reverse[$id] ?? []) as $from_id) {
                if (!isset($sink_reachable[$from_id])) {
                    $sink_reachable[$from_id] = true;
                    $queue[] = $from_id;
                }
            }

            foreach ((array) ($this->specialization_links[$id] ?? []) as $linked_id) {
                if (!isset($sink_reachable[$linked_id])) {
                    $sink_reachable[$linked_id] = true;
                    $queue[] = $linked_id;
                }
            }
        }

        // The edges are shared with the graph: the few kept go in a new array rather than the graph's
        // being copied to unset the rest.
        $forward_edges = [];

        foreach ($sink_reachable === [] ? [] : $this->forward_edges as $from_id => $destinations) {
            if (!isset($sink_reachable[$from_id])) {
                continue;
            }

            // Only the edges a flow can take, in the same order whichever order the analysis of the files
            // added them in: the traces of the flows reported depend on the order the states are walked in.
            foreach ($destinations as $to_id => $_) {
                if (!isset($sink_reachable[$to_id]) || !isset($this->nodes[$to_id])) {
                    unset($destinations[$to_id]);
                }
            }

            if (count($destinations) > 1) {
                ksort($destinations, SORT_STRING);
            }
            $forward_edges[$from_id] = $destinations;
        }

        $this->forward_edges = $forward_edges;
        unset($forward_edges);

        // The states, and so where flows converge (see enterConvergence()) and the traces of the flows
        // reported, depend on the order the call sites of a node are left through (see walk()).
        foreach ($this->specializations as $id => $specializations) {
            if (count($specializations) > 1) {
                ksort($specializations, SORT_STRING);
                $this->specializations[$id] = $specializations;
            }
        }

        $this->computeObservableDepths($reverse);
        $this->computeTaintAddingReachable($reverse);

        return $sink_reachable;
    }

    /**
     * Node id => the nodes linked to it by a specialization, either way. Most nodes are linked to a single node, which
     * needs no array. They take a walk of the whole graph: the resolutions of a graph share them.
     *
     * @param array<string, array<string, Path>> $forward_edges
     * @param array<string, string|DataFlowNode> $nodes rows of $table
     * @param array<string, string|DataFlowNode> $sources rows of $table
     * @return array<string, string|non-empty-list<string>>
     * @psalm-mutation-free
     */
    public static function linkSpecializations(
        array $forward_edges,
        array $nodes,
        array $sources,
        NodeTable $table,
    ): array {
        $links = [];

        // most ids are of no specialization: they are told apart here rather than by a call for each
        foreach ($forward_edges as $from_id => $destinations) {
            if (str_contains($from_id, TaintFlowGraph::SPECIALIZATION_SEPARATOR) && !isset($links[$from_id])) {
                self::linkSpecialization($links, $from_id);
            }

            foreach ($destinations as $to_id => $_) {
                if (str_contains($to_id, TaintFlowGraph::SPECIALIZATION_SEPARATOR) && !isset($links[$to_id])) {
                    self::linkSpecialization($links, $to_id);
                }
            }
        }

        // Specialization links taken from the unspecialized_id of the nodes, rather than from their ids, as
        // well (see linkSpecialization()). Sinks are registered in $nodes too, but sources are not. A row the
        // table encodes is specialized only with the id of its specialization (see NodeTable::encode()).
        foreach ($nodes as $id => $row) {
            if (!is_string($row)
                || (str_contains($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR) && !isset($links[$id]))
            ) {
                self::linkSpecializationByField($links, $id, $row, $table);
            }
        }

        foreach ($sources as $id => $row) {
            if (!is_string($row)
                || (str_contains($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR) && !isset($links[$id]))
            ) {
                self::linkSpecializationByField($links, $id, $row, $table);
            }
        }

        // A specialized node holds its own copy of the id of its unspecialized form: link it to the string the
        // keys of $links hold instead.
        $ids = array_keys($links);
        $ids = array_combine($ids, $ids);

        $specialization_links = [];

        foreach ($links as $id => $linked_ids) {
            if (count($linked_ids) === 1) {
                $linked_id = array_key_first($linked_ids);
                $specialization_links[$id] = $ids[$linked_id] ??= $linked_id;
            } else {
                $specialization_links[$id] = array_keys($linked_ids);
            }
        }

        return $specialization_links;
    }

    /**
     * If $id is a specialized node id, links it and its unspecialized base: during resolution the walk maps
     * freely between a node's specialized and de-specialized forms. The link is derived from the id string
     * because specialized nodes are not always registered in $this->specializations (e.g. specialized
     * source and sink nodes).
     *
     * @param array<string, non-empty-array<string, true>> $links
     * @param-out array<string, non-empty-array<string, true>> $links
     * @psalm-capabilities write-refs
     */
    private static function linkSpecialization(array &$links, string $id): void
    {
        $pos = strpos($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR);

        if ($pos === false) {
            return;
        }

        $unspecialized_id = substr($id, 0, $pos);

        $links[$id][$unspecialized_id] = true;
        $links[$unspecialized_id][$id] = true;
    }

    /**
     * Like linkSpecialization(), but derives the unspecialized form from the node's unspecialized_id, so
     * the link is recorded even for a specialized node whose id was not built with the separator.
     *
     * @param array<string, non-empty-array<string, true>> $links
     * @param-out array<string, non-empty-array<string, true>> $links
     * @psalm-capabilities write-refs
     */
    private static function linkSpecializationByField(
        array &$links,
        string $id,
        string|DataFlowNode $row,
        NodeTable $table,
    ): void {
        $unspecialized_id = $table->getUnspecializedId($id, $row);

        if ($unspecialized_id === null) {
            return;
        }

        $links[$id][$unspecialized_id] = true;
        $links[$unspecialized_id][$id] = true;
    }

    /**
     * A flow goes through a pass-through node (see isPassThroughNode()) as if the edges to it led to where its single
     * edge leads. The edges to such a node are made edges to the end of the chain of pass-through nodes they start (see
     * $skipped_chains) and remove the taints the chain removes, so that no state is made for the nodes of the chain:
     * where many flows meet, each node of the chain would hold a state for each of them, and a convergence (see
     * enterConvergence()) of each key. A pass-through node keeps its edge, for the entries walked from it.
     */
    private function contractPassThroughNodes(): void
    {
        /** @var array<string, true> $checked the nodes found not to be pass-through nodes */
        $checked = [];

        // pass-through node => the end of its chain (null in a cycle), and the taints the chain removes
        /** @var array<string, ?string> $chain_ends */
        $chain_ends = [];

        /** @var array<string, int> $chain_removed */
        $chain_removed = [];

        $rewritten = [];

        foreach ($this->forward_edges as $from_id => $destinations) {
            if (count($destinations) === 1 && $this->isPassThroughNode($from_id, $checked)) {
                continue;
            }

            $changed = false;

            foreach ($destinations as $to_id => $path) {
                $end_id = $this->getChainEnd($to_id, $checked, $chain_ends, $chain_removed);

                if ($end_id === null || $end_id === $from_id || isset($destinations[$end_id])) {
                    continue;
                }

                $removed_taints = $chain_removed[$to_id];

                if ($removed_taints !== 0) {
                    // what a decoder gives back depends on the taints its edge removes (see walkEdges())
                    if (isset($this->decoded_taints[$this->path_type_ids[$path->type]
                        ?? $this->getPathTypeId($path->type)])
                    ) {
                        continue;
                    }

                    $path = new Path(
                        $path->type,
                        $path->length,
                        $path->added_taints,
                        $path->removed_taints | $removed_taints,
                        $path->restored_taints,
                    );
                }

                unset($destinations[$to_id]);
                $destinations[$end_id] = $path;
                $chain = $this->skipped_chains[$from_id] ?? null;

                if ($chain === null) {
                    $this->skipped_chains[$from_id] = $to_id;
                } elseif (is_string($chain)) {
                    $this->skipped_chains[$from_id] = [$this->skipped_chain_ends[$chain] => $chain, $end_id => $to_id];
                } else {
                    $chain[$end_id] = $to_id;
                    $this->skipped_chains[$from_id] = $chain;
                }

                $this->skipped_chain_ends[$to_id] = $end_id;
                $changed = true;
            }

            if ($changed) {
                if (count($destinations) > 1) {
                    ksort($destinations, SORT_STRING);
                }

                $rewritten[$from_id] = $destinations;
            }
        }

        foreach ($rewritten as $from_id => $destinations) {
            $this->forward_edges[$from_id] = $destinations;
        }
    }

    /**
     * The end of the chain of pass-through nodes starting at node $id, if it is one, and not in a cycle: records it,
     * and the taints the chain removes, for each node of the chain
     *
     * @param array<string, true> $checked
     * @param array<string, ?string> $chain_ends
     * @param array<string, int> $chain_removed
     */
    private function getChainEnd(string $id, array &$checked, array &$chain_ends, array &$chain_removed): ?string
    {
        if (array_key_exists($id, $chain_ends)) {
            return $chain_ends[$id];
        }

        $nodes = [];
        $seen = [];
        $end_id = $id;

        while (!array_key_exists($end_id, $chain_ends) && $this->isPassThroughNode($end_id, $checked)) {
            if (isset($seen[$end_id])) {
                foreach ($nodes as $node_id) {
                    $chain_ends[$node_id] = null;
                }

                return null;
            }

            $seen[$end_id] = true;
            $nodes[] = $end_id;
            $end_id = $this->pass_through_next[$end_id];
        }

        if ($nodes === []) {
            return null;
        }

        $removed_taints = 0;

        if (array_key_exists($end_id, $chain_ends)) {
            $removed_taints = $chain_removed[$end_id] ?? 0;
            $end_id = $chain_ends[$end_id];
        }

        for ($i = count($nodes) - 1; $i >= 0; $i--) {
            $node_id = $nodes[$i];
            $removed_taints |= $this->forward_edges[$node_id][$this->pass_through_next[$node_id]]->removed_taints;
            $chain_ends[$node_id] = $end_id;
            $chain_removed[$node_id] = $removed_taints;
        }

        return $end_id;
    }

    /**
     * Whether node $id is a pass-through node, recording where its edge leads if so: that edge is single and plain (it
     * observes, opens and closes no assignment, and adds, decodes and restores no taint) and leads to no sink, the node
     * is no sink, source, property, global, shared state, specialized node or exit, and has a location. The fetches
     * past it observe what they observe past the node it leads to (see computeObservableDepths()).
     *
     * @param array<string, true> $checked
     */
    private function isPassThroughNode(string $id, array &$checked): bool
    {
        if (isset($this->pass_through_next[$id])) {
            return true;
        }

        $destinations = $this->forward_edges[$id] ?? [];

        if (count($destinations) !== 1 || isset($checked[$id])) {
            return false;
        }

        $to_id = array_key_first($destinations);
        $path = $destinations[$to_id];
        $path_type = $this->path_type_ids[$path->type] ?? $this->getPathTypeId($path->type);

        // the edges to a node no row registers are dropped (see prepareGraph())
        $row = $this->nodes[$id] ?? null;

        if ($path->added_taints !== 0
            || $path->restored_taints !== 0
            || isset($this->sinks[$id])
            || isset($this->sinks[$to_id])
            || isset($this->sources[$id])
            || isset($this->shared_state[$id])
            || isset($this->closures[$id])
            || isset($this->specializations[$id])
            || !isset($this->neutral_path_types[$path_type])
            || isset($this->decoded_taints[$path_type])
            || $row === null
            || !$this->table->hasLocation($row)
            || $this->table->getSpecializationKey($id, $row) !== null
            || !$this->isWalkedFrom($row)
            || DataFlowNode::isPropertyOrGlobal($id)
        ) {
            $checked[$id] = true;

            return false;
        }

        $this->pass_through_next[$id] = $to_id;
        $this->pass_through_path_types[$id] = $path_type;

        return true;
    }

    /**
     * The first node of the chain of pass-through nodes the edge from $from_id to $to_id skips, if it skips one
     *
     * @psalm-mutation-free
     */
    private function getSkippedChain(string $from_id, string $to_id): ?string
    {
        $chains = $this->skipped_chains[$from_id] ?? null;

        if (is_string($chains)) {
            return $this->skipped_chain_ends[$chains] === $to_id ? $chains : null;
        }

        return $chains[$to_id] ?? null;
    }

    /**
     * The open assignments $open_assignments of a flow taking an edge to $to_id, scoped to the element slot of each
     * node of the chain it skips from $first_id (see scopeSlot())
     *
     * @psalm-external-mutation-free
     */
    private function scopeSlotThroughChain(int $open_assignments, string $first_id, string $to_id): int
    {
        for ($id = $first_id; $id !== $to_id; $id = $this->pass_through_next[$id]) {
            $slot = $this->open_assignment_slots[$open_assignments];

            // the nodes of the chain have a location: only an element slot can change there
            if ($slot < 0) {
                break;
            }

            $open_assignments = $this->scopeSlot($open_assignments, $slot, $id);
        }

        return $open_assignments;
    }

    /**
     * Computes, for each node, how many of the innermost open assignments of each expression type a fetch
     * reachable from it can observe: a flow forgets the others there (see truncateOpenAssignments()), as
     * they can't decide where it goes (see getNextOpenAssignments()).
     *
     * An assignment wraps the value one level deeper, and a fetch unwraps it one level: one of a given array
     * key or property (or an array key fetch) observes the innermost open assignment of its expression type,
     * and then any fetch closes it. So the depth observable from a node is the largest, over the paths from
     * it, of the depths below its innermost open assignment a fetch on the path observes. The paths follow
     * the specialization links both ways, which covers the calls entered and exited.
     *
     * The depths are capped at MAX_OPEN_ASSIGNMENT_DEPTH, which also bounds a cycle of fetches.
     *
     * @param array<string, string|list<string>> $reverse
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function computeObservableDepths(array $reverse): void
    {
        // the nodes to go through, each once whatever the times its depths grew since
        /** @var array<string, true> $queue */
        $queue = [];

        /** @var array<int, array<string, int>> $observed_depths depths past an edge => path type => depths before it */
        $observed_depths = [];

        foreach ($this->forward_edges as $from_id => $destinations) {
            $depths = 0;

            foreach ($destinations as $path) {
                // An edge alone observes either zero or one depth per family, so their maximum is their union.
                $depths |= $observed_depths[0][$path->type] ??= $this->getObservedDepths(
                    0,
                    $this->getPathTypeId($path->type),
                );
            }

            if ($depths !== 0) {
                $this->observable_depths[$from_id] = $depths;
                $queue[$from_id] = true;
            }
        }

        // whenever the depths of a node grow, so may those of the nodes with an edge to it
        while ($queue) {
            $id = array_key_last($queue);
            unset($queue[$id]);
            $depths = $this->observable_depths[$id];

            foreach ((array) ($reverse[$id] ?? []) as $from_id) {
                $path = $this->forward_edges[$from_id][$id] ?? null;

                if ($path !== null) {
                    $this->raiseObservableDepths(
                        $queue,
                        $from_id,
                        $observed_depths[$depths][$path->type] ??= $this->getObservedDepths(
                            $depths,
                            $this->getPathTypeId($path->type),
                        ),
                    );
                }
            }

            foreach ((array) ($this->specialization_links[$id] ?? []) as $linked_id) {
                $this->raiseObservableDepths($queue, $linked_id, $depths);
            }
        }
    }

    /**
     * @param array<string, true> $queue
     * @param-out array<string, true> $queue
     * @psalm-external-mutation-free
     */
    private function raiseObservableDepths(array &$queue, string $id, int $depths): void
    {
        $previous = $this->observable_depths[$id] ?? 0;

        if ($depths === $previous) {
            return;
        }

        $depths = self::maxDepths($previous, $depths);

        if ($depths !== $previous) {
            $this->observable_depths[$id] = $depths;
            // moved to the end even if queued: left in its place, the nodes leading to it are usually raised more
            unset($queue[$id]);
            $queue[$id] = true;
        }
    }

    /**
     * The observable depths (see computeObservableDepths()) from a node with an edge of type $path_type to a
     * node from which they are $depths
     *
     * @psalm-mutation-free
     */
    private function getObservedDepths(int $depths, int $path_type): int
    {
        [$observed_family, , $closed_family, $added_family] = $this->path_type_effects[$path_type];

        if (isset($this->array_conversion_path_types[$path_type])) {
            // it observes the innermost open assignment of every expression type (see getNextOpenAssignments())
            $result = $depths;

            foreach (self::FAMILIES as $family => $_) {
                $result = self::maxDepths($result, 1 << ($family * self::DEPTH_BITS));
            }

            return $result;
        }

        if ($observed_family === -1 && $closed_family === -1 && $added_family === -1) {
            return $depths;
        }

        $result = 0;

        foreach (self::FAMILIES as $family => $_) {
            $shift = $family * self::DEPTH_BITS;
            $depth = ($depths >> $shift) & self::DEPTH_MASK;

            if ($added_family === $family) {
                $depth = max(0, $depth - 1);
            } elseif ($closed_family === $family) {
                // closing it shows the next one to the fetches past it, and this fetch may observe it
                $depth = $depth > 0 || $observed_family === $family ? $depth + 1 : 0;
            } elseif ($observed_family === $family) {
                $depth = max(1, $depth);
            }

            $result |= min($depth, self::MAX_OPEN_ASSIGNMENT_DEPTH) << $shift;
        }

        return $result;
    }

    /**
     * @psalm-pure
     */
    private static function maxDepths(int $a, int $b): int
    {
        $result = 0;

        foreach (self::FAMILIES as $family => $_) {
            $mask = self::DEPTH_MASK << ($family * self::DEPTH_BITS);
            $result |= max($a & $mask, $b & $mask);
        }

        return $result;
    }

    /**
     * @param array<string, string|list<string>> $reverse
     * @psalm-external-mutation-free
     */
    private function computeTaintAddingReachable(array $reverse): void
    {
        $queue = [];

        foreach ($this->forward_edges as $from_id => $destinations) {
            foreach ($destinations as $path) {
                if ($path->added_taints !== 0) {
                    $this->taint_adding_reachable[$from_id] = true;
                    $queue[] = $from_id;

                    break;
                }
            }
        }

        while ($queue) {
            $id = array_pop($queue);

            foreach ((array) ($reverse[$id] ?? []) as $from_id) {
                if (!isset($this->taint_adding_reachable[$from_id])) {
                    $this->taint_adding_reachable[$from_id] = true;
                    $queue[] = $from_id;
                }
            }

            foreach ((array) ($this->specialization_links[$id] ?? []) as $linked_id) {
                if (!isset($this->taint_adding_reachable[$linked_id])) {
                    $this->taint_adding_reachable[$linked_id] = true;
                    $queue[] = $linked_id;
                }
            }
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function getPathTypeId(string $path_type): int
    {
        if (isset($this->path_type_ids[$path_type])) {
            return $this->path_type_ids[$path_type];
        }

        $id = count($this->path_types);
        $this->path_type_ids[$path_type] = $id;
        $this->path_types[] = $path_type;
        $this->path_type_effects[] = self::getPathTypeEffects($path_type);

        if (isset(DataFlowGraph::DECODED_TAINTS[$path_type])) {
            $this->decoded_taints[$id] = DataFlowGraph::DECODED_TAINTS[$path_type];
        }

        if (str_ends_with($path_type, TaintFlowGraph::ARRAY_CONVERSION_SUFFIX)) {
            $this->array_conversion_path_types[$id] = true;
        } elseif (str_starts_with($path_type, DataFlowGraph::OVERWRITE_PREFIX)) {
            $this->overwrite_path_types[$id] = true;
        } elseif ($this->path_type_effects[$id] === [-1, null, -1, -1, null, false]) {
            $this->neutral_path_types[$id] = true;
        }

        return $id;
    }

    /**
     * What an edge of type $path_type does with the open assignments of a flow, as shouldIgnoreFetch() and
     * applyPathType() treat them, except that the array keys are at the level of the array values (see
     * FAMILIES). The edge to what an array becomes once its value under a key is replaced (see
     * ArrayAssignmentAnalyzer::getOverwritePathType()) has that key prefixed with '!' as observed key, and observes,
     * closes and adds nothing (see getNextOpenAssignments()).
     *
     * @return array{-1|0|1, ?string, -1|0|1, -1|0|1, ?string, bool}
     * @psalm-pure
     */
    private static function getPathTypeEffects(string $path_type): array
    {
        if ($path_type === 'arraykey-assignment') {
            return [-1, null, -1, self::ARRAY_FAMILY, null, false];
        }

        if ($path_type === 'arraykey-fetch') {
            // it fetches the key '' (see classPassesFetch()): not the key of a value assigned under a known key
            return [self::ARRAY_FAMILY, '', self::ARRAY_FAMILY, -1, null, false];
        }

        $foreach_marker = null;
        $fetches_elements = str_starts_with($path_type, 'arrayvalue-fetch@');

        if ($fetches_elements || str_starts_with($path_type, 'arrayvalue-assignment@')) {
            $foreach_marker = substr($path_type, (int) strpos($path_type, '@') + 1);
        }

        if (str_starts_with($path_type, DataFlowGraph::OVERWRITE_PREFIX)) {
            return [-1, '!' . substr($path_type, strlen(DataFlowGraph::OVERWRITE_PREFIX)), -1, -1, null, false];
        }

        if ($path_type === DataFlowGraph::SERIALIZATION_PATH_TYPE) {
            // what a value holds, all in the string it is encoded in (see getClass())
            return [-1, null, -1, self::ARRAY_FAMILY, null, false];
        }

        if ($path_type === DataFlowGraph::UNSERIALIZATION_PATH_TYPE
            || $path_type === DataFlowGraph::TEXT_UNSERIALIZATION_PATH_TYPE
        ) {
            // the value decoded from a string is the one encoded in it: that closes its innermost open array
            // assignment, whatever it is, without a fetch observing it (see applyPathType())
            return [-1, null, self::ARRAY_FAMILY, -1, null, false];
        }

        $observed_family = -1;
        $observed_key = null;
        $closed_family = -1;
        $added_family = -1;

        foreach (self::FAMILIES as $family => $expression_type) {
            if (str_starts_with($path_type, $expression_type . '-fetch-')) {
                $observed_family = $family;
                $observed_key = substr($path_type, strlen($expression_type) + 7);
            }

            if (str_starts_with($path_type, $expression_type . '-fetch')) {
                $closed_family = $family;
            } elseif (str_starts_with($path_type, $expression_type . '-assignment')) {
                $added_family = $family;
            }
        }

        if ($path_type === 'arrayvalue-fetch' || $fetches_elements) {
            // the values under any key: not what was assigned to a key (see VALUES_KEY)
            $observed_family = self::ARRAY_FAMILY;
            $observed_key = self::VALUES_KEY;
        }

        return [$observed_family, $observed_key, $closed_family, $added_family, $foreach_marker, $fetches_elements];
    }

    /**
     * @param array{list<int>, list<int>} $made
     * @param array{int, int} $closed
     * @psalm-external-mutation-free
     */
    private function internOpenAssignments(array $made, array $closed, int $slot = self::NO_SLOT): int
    {
        [$array_made, $property_made] = $made;
        [$array_closed, $property_closed] = $closed;
        $array_key = implode(',', $array_made);
        $property_key = implode(',', $property_made);
        $key = $slot . '|' . $array_key . '|' . $array_closed . '|' . $property_key . '|' . $property_closed;

        if (isset($this->open_assignment_ids[$key])) {
            return $this->open_assignment_ids[$key];
        }

        $id = count($this->open_assignments);
        $this->open_assignment_ids[$key] = $id;

        // equal lists and pairs share one array
        $this->open_assignments[] = [
            $this->open_assignment_made_pairs[$array_key . '|' . $property_key] ??= [
                $this->open_assignment_lists[$array_key] ??= $array_made,
                $this->open_assignment_lists[$property_key] ??= $property_made,
            ],
            $this->open_assignment_closed_pairs[$array_closed . '|' . $property_closed] ??= $closed,
        ];
        $this->open_assignment_slots[] = $slot;

        if ($array_made === []
            && $property_made === []
            && ($array_closed === self::NO_CALL || $array_closed === self::FORGOTTEN)
            && ($property_closed === self::NO_CALL || $property_closed === self::FORGOTTEN)
        ) {
            $this->empty_open_assignments[$id] = true;
        }

        return $id;
    }

    /**
     * Keeps the innermost open assignments of an expression type a flow can keep (see
     * MAX_OPEN_ASSIGNMENT_DEPTH and MAX_CALL_OPEN_ASSIGNMENT_DEPTH)
     *
     * @param array{list<int>, list<int>} $made
     * @param array{int, int} $closed
     * @param 0|1 $family
     * @param-out array{list<int>, list<int>} $made
     * @param-out array{int, int} $closed
     * @psalm-capabilities write-refs
     */
    private static function capMadeOpenAssignments(array &$made, array &$closed, int $family): void
    {
        $depth = $closed[$family] === self::NO_CALL
            ? self::MAX_OPEN_ASSIGNMENT_DEPTH
            : self::MAX_CALL_OPEN_ASSIGNMENT_DEPTH;

        if (count($made[$family]) > $depth) {
            Perf\Collector::cap(
                $closed[$family] === self::NO_CALL ? 'taint.open_assignment_depth' : 'taint.call_open_assignment_depth',
            );
        }

        self::capOpenAssignments($made, $closed, $family, $depth);
    }

    /**
     * Keeps the innermost $depth open assignments of an expression type
     *
     * @param array{list<int>, list<int>} $made
     * @param array{int, int} $closed
     * @param 0|1 $family
     * @param-out array{list<int>, list<int>} $made
     * @param-out array{int, int} $closed
     * @psalm-capabilities write-refs
     */
    private static function capOpenAssignments(array &$made, array &$closed, int $family, int $depth): void
    {
        if (count($made[$family]) <= $depth) {
            return;
        }

        $made[$family] = $depth === 0 ? [] : array_slice($made[$family], -$depth);

        // what is below the innermost ones is not known anymore
        if ($closed[$family] !== self::NO_CALL) {
            $closed[$family] = self::FORGOTTEN;
        }
    }

    /**
     * The open assignments of a flow with open assignments $open_assignments after it takes an edge of type
     * $path_type, IGNORED if shouldIgnoreFetch() ignores that edge, or OBSERVES_CALL if that depends on an
     * open assignment of the call entering the flow's context, which the flow doesn't know.
     *
     * A fetch only observes and closes the innermost open assignment of its expression type, and an
     * assignment only adds one to its own: the open assignments of each expression type are a stack of their
     * own, and how they interleave doesn't matter. Array keys share the stack of array values (see FAMILIES).
     *
     * @psalm-external-mutation-free
     */
    private function getNextOpenAssignments(int $open_assignments, int $path_type): int
    {
        $key = self::packKey($open_assignments, $path_type, 32);

        if (isset($this->open_assignment_transitions[$key])) {
            return $this->open_assignment_transitions[$key];
        }

        [$observed_family, $observed_key] = $this->path_type_effects[$path_type];
        [$made, $closed] = $this->open_assignments[$open_assignments];
        $array_assignments = $made[self::ARRAY_FAMILY];

        // the innermost open array assignment the flow made, if any: the overwrites of a flow anywhere in an array
        // (see addOverwrite()) are no assignment, and only ever below the others
        $innermost = $array_assignments
            && !isset($this->overwrite_path_types[$array_assignments[count($array_assignments) - 1]])
            ? $array_assignments[count($array_assignments) - 1]
            : -1;
        $property_assignments = $made[self::PROPERTY_FAMILY];
        $innermost_property = $property_assignments ? $property_assignments[count($property_assignments) - 1] : -1;

        if (isset($this->array_conversion_path_types[$path_type])) {
            // An array converts to "Array", or to 0/1, never to what it holds: the conversion takes nothing the
            // flow put in an array as its innermost open assignment, under a key or as a key. That's the one it
            // made last, past any open assignment of a property it made: those of the call entering its context
            // are all outer ones. How the two expression types interleave where it made both isn't known, so the
            // flow goes on, and where it made none, the innermost one is the call's (see passesConversion()). A
            // value encoded in a string (see DataFlowGraph::SERIALIZATION_PATH_TYPE) isn't in an array, and a flow
            // anywhere in an array is all of one.
            if ($innermost >= 0 || $property_assignments) {
                $next = $innermost >= 0
                    && !$property_assignments
                    && $this->path_types[$innermost] !== DataFlowGraph::SERIALIZATION_PATH_TYPE
                    ? self::IGNORED
                    : $open_assignments;
            } elseif ($array_assignments
                || $closed[self::ARRAY_FAMILY] === self::NO_CALL
                || $closed[self::ARRAY_FAMILY] === self::FORGOTTEN
                || $closed[self::PROPERTY_FAMILY] === self::NO_CALL
                || $closed[self::PROPERTY_FAMILY] === self::FORGOTTEN
            ) {
                // there is none, or the flow doesn't know it
                $next = $open_assignments;
            } else {
                $next = self::OBSERVES_CALL;
            }
        } elseif ($observed_family === -1 && $observed_key !== null) {
            // The replacement of the value under a key (see getPathTypeEffects()) stops a flow of what was
            // assigned under that key, where the flow knows that's its innermost open array assignment. Any other
            // goes on, also one that doesn't know it: deciding that for each call entering its context, in
            // filters, would lose the precision of the fetches in them (see getAssignmentClass()) for no flow
            // they would take otherwise. Nor is it an observation keeping the open assignments of the flows
            // reaching it (see computeObservableDepths()): where no fetch past it can observe the one it would
            // stop, the flow goes on as it did through the plain edge it replaces. A flow anywhere in the array
            // isn't under that key anymore, though (see addOverwrite()).
            if ($innermost >= 0) {
                $next = self::classPassesFetch($this->getClass($innermost, self::ARRAY_FAMILY), $observed_key)
                    ? $open_assignments
                    : self::IGNORED;
            } else {
                $anywhere = $this->isAnywhereInArray($made, $closed);

                $next = $anywhere === null
                    ? self::OBSERVES_CALL
                    : ($anywhere ? $this->addOverwrite($open_assignments, $path_type) : $open_assignments);
            }
        } elseif ($observed_family === -1) {
            $next = $this->applyPathType($open_assignments, $path_type);
        } elseif ($made[$observed_family] && $made[$observed_family][count($made[$observed_family]) - 1] < 0) {
            // one of the call put back
            $next = self::OBSERVES_CALL;
        } elseif ($this->isOverwrittenAnywhere($made)) {
            // A fetch from an array the flow is anywhere in but under the keys overwritten (see addOverwrite()):
            // not of one of those, and else anywhere in what it fetches (see applyPathType())
            $overwrite = $observed_family === self::ARRAY_FAMILY && $observed_key !== ''
                ? $this->path_type_ids[DataFlowGraph::OVERWRITE_PREFIX . (string) $observed_key] ?? -1
                : -1;

            $next = $overwrite !== -1 && in_array($overwrite, $array_assignments, true)
                ? self::IGNORED
                : $this->applyPathType($open_assignments, $path_type);
        } elseif ($observed_family === self::ARRAY_FAMILY ? $innermost !== -1 : $innermost_property !== -1) {
            $next = self::classPassesFetch(
                $this->getClass(
                    $observed_family === self::ARRAY_FAMILY ? $innermost : $innermost_property,
                    $observed_family,
                ),
                $observed_key ?? '',
            ) ? $this->applyPathType($open_assignments, $path_type) : self::IGNORED;
        } elseif ($closed[$observed_family] !== self::NO_CALL && $closed[$observed_family] !== self::FORGOTTEN) {
            $next = self::OBSERVES_CALL;
        } else {
            // there is none, or the flow doesn't know it
            $next = $this->applyPathType($open_assignments, $path_type);
        }

        $this->open_assignment_transitions[$key] = $next;

        return $next;
    }

    /**
     * The depth in the open assignments of the call entering their context of the innermost open assignment of
     * type $family of flows with open assignments $open_assignments, which is one of those of the call
     *
     * @psalm-mutation-free
     */
    private function getObservedCallDepth(int $open_assignments, int $family): int
    {
        [$made, $closed] = $this->open_assignments[$open_assignments];
        $innermost = $made[$family] ? $made[$family][count($made[$family]) - 1] : 0;

        return $innermost < 0 ? -$innermost : $closed[$family] + 1;
    }

    /**
     * The open assignments of a flow with open assignments $open_assignments after it takes an edge of type
     * $path_type that it doesn't ignore: a fetch closes the innermost open assignment of its expression
     * type, and an assignment adds one to its own.
     *
     * @psalm-external-mutation-free
     */
    private function applyPathType(int $open_assignments, int $path_type): int
    {
        [, , $closed_family, $added_family, $foreach_marker, $fetches_elements] = $this->path_type_effects[$path_type];

        if ($closed_family === -1 && $added_family === -1) {
            return $open_assignments;
        }

        [$made, $closed] = $this->open_assignments[$open_assignments];
        $slot = $this->open_assignment_slots[$open_assignments];

        if ($closed_family !== -1) {
            $array_assignments = $made[self::ARRAY_FAMILY];
            $made_overwrites = $array_assignments
                && isset($this->overwrite_path_types[$array_assignments[count($array_assignments) - 1]]);

            if ($made_overwrites && !$made[self::PROPERTY_FAMILY]) {
                // Anywhere in an array but under the keys overwritten (see addOverwrite()): a fetch takes the flow
                // anywhere in what it fetches, where those keys aren't overwritten, nor those overwritten in the
                // array of the call entering its context (see composeOpenAssignments()). The decoding of a string
                // closes nothing it put in one.
                if ($this->path_types[$path_type] !== DataFlowGraph::UNSERIALIZATION_PATH_TYPE
                    && $this->path_types[$path_type] !== DataFlowGraph::TEXT_UNSERIALIZATION_PATH_TYPE
                ) {
                    $made[self::ARRAY_FAMILY] = [];

                    if ($closed[self::ARRAY_FAMILY] !== self::NO_CALL
                        && $closed[self::ARRAY_FAMILY] !== self::FORGOTTEN
                    ) {
                        $closed[self::ARRAY_FAMILY]++;
                    }
                }
            } elseif ($closed_family === self::ARRAY_FAMILY
                ? $array_assignments && !$made_overwrites
                : $made[$closed_family] !== []
            ) {
                $closed_assignment = array_pop($made[$closed_family]);

                if ($foreach_marker !== null && $fetches_elements && $closed_assignment !== null) {
                    $slot = $this->getSlot($foreach_marker, $closed_assignment);
                }
            } elseif ($closed[$closed_family] !== self::NO_CALL && $closed[$closed_family] !== self::FORGOTTEN) {
                // past MAX_CALL_OPEN_ASSIGNMENT_DEPTH, FORGOTTEN
                $closed[$closed_family]++;

                if ($foreach_marker !== null && $fetches_elements && $closed[$closed_family] !== self::FORGOTTEN) {
                    // one of the call entering the context, by its depth there
                    $slot = $this->getSlot($foreach_marker, -$closed[$closed_family]);
                }
            }
        }

        if ($added_family !== -1) {
            if ($this->path_types[$path_type] === 'arraykey-assignment') {
                // A key is no array or object: the flow is in none but the one it's a key of. Forgetting the open
                // assignments it had, as forgetOpenAssignments() does, makes one state of the flows into a key.
                $made = [[], []];
                $closed = array_map(
                    static fn(int $depth): int => $depth === self::NO_CALL ? $depth : self::FORGOTTEN,
                    $closed,
                );
            }

            if ($foreach_marker !== null
                && !$fetches_elements
                && $slot >= 0
                && $this->slots[$slot][0] === $foreach_marker
            ) {
                // the value of the element, or what was made of it, back under its key
                $made[$added_family][] = $this->slots[$slot][1];
                $slot = self::NO_SLOT;
            } else {
                $made[$added_family][] = $path_type;
            }

            self::capMadeOpenAssignments($made, $closed, $added_family);
        }

        return $this->internOpenAssignments($made, $closed, $slot);
    }

    /**
     * The id of the slot of the element of the foreach loop marked $foreach_marker whose open assignment, as a
     * path type id, is $assignment
     *
     * @psalm-external-mutation-free
     */
    private function getSlot(string $foreach_marker, int $assignment): int
    {
        $key = $assignment . ' ' . $foreach_marker;

        if (!isset($this->slot_ids[$key])) {
            $this->slot_ids[$key] = count($this->slots);
            $this->slots[] = [$foreach_marker, $assignment];
        }

        return $this->slot_ids[$key];
    }

    /**
     * The open assignments $open_assignments, with element slot $slot, of a flow reaching node $node_id: without
     * the slot if the value of the element may outlive the iteration it was fetched in there. That's where it
     * may be kept: in a node without a location (a property, ...), in a variable of the body of the loop, which
     * the next iterations see, or in the function of the loop out of the loop, the function being called again
     * through its parameters and left through its return value. In the body walk of a specialized call, only
     * the first is known.
     *
     * @psalm-external-mutation-free
     */
    private function scopeSlot(int $open_assignments, int $slot, string $node_id): int
    {
        $row = $this->getRow($node_id);

        if ($row === null || !$this->table->hasLocation($row)) {
            $scoped_slot = $slot === self::INHERITED_SLOT ? self::BLOCKED_SLOT : self::NO_SLOT;
        } elseif ($slot >= 0) {
            $foreach_marker = $this->slots[$slot][0];
            [$file_path, $function_start, $function_end, $start, $end, $body_start]
                = $this->foreach_markers[$foreach_marker] ??= self::parseForeachMarker($foreach_marker);

            [$raw_file_start, $raw_file_end] = $this->table->getRawBounds($row);

            $scoped_slot = $this->table->getFilePath($row) === $file_path
                && $raw_file_start >= $function_start
                && $raw_file_end <= $function_end
                && ($raw_file_start < $start
                    || $raw_file_end > $end
                    || ($raw_file_start >= $body_start && str_starts_with($this->table->getLabel($row), '$')))
                ? self::NO_SLOT
                : $slot;
        } else {
            return $open_assignments;
        }

        if ($scoped_slot === $slot) {
            return $open_assignments;
        }

        [$made, $closed] = $this->open_assignments[$open_assignments];

        return $this->internOpenAssignments($made, $closed, $scoped_slot);
    }

    /**
     * @return array{string, int, int, int, int, int}
     * @psalm-pure
     */
    private static function parseForeachMarker(string $foreach_marker): array
    {
        $parts = explode(':', $foreach_marker, 6);

        return [
            $parts[5] ?? '',
            (int) $parts[0],
            (int) ($parts[1] ?? 0),
            (int) ($parts[2] ?? 0),
            (int) ($parts[3] ?? 0),
            (int) ($parts[4] ?? 0),
        ];
    }

    /**
     * Whether a flow that made the open assignments $made is anywhere in an array but under the keys it went
     * through the overwrites of (see addOverwrite()): the open assignments it made are only those overwrites.
     *
     * @param array{list<int>, list<int>} $made
     * @psalm-mutation-free
     */
    private function isOverwrittenAnywhere(array $made): bool
    {
        $array_assignments = $made[self::ARRAY_FAMILY];

        return $array_assignments !== []
            && $made[self::PROPERTY_FAMILY] === []
            && isset($this->overwrite_path_types[$array_assignments[count($array_assignments) - 1]]);
    }

    /**
     * Whether a flow that made the open assignments $made, and closed $closed of those of the call entering its
     * context, is anywhere in an array, rather than under a key or in a property of it: it has no open
     * assignment but overwrites (see addOverwrite()). Null if that depends on the open assignments of the call,
     * which it doesn't know (see passesAnywhere()). A flow that forgot those of an array doesn't know it is.
     *
     * One that only forgot those of a property still asks the call: they are forgotten where no fetch of a
     * property can observe them (see truncateOpenAssignments()), and a flow taken anywhere in the array only
     * stops at a fetch of the key overwritten, which takes the value that replaced it, also where the flow of the
     * call was in a property of the array (an object implementing ArrayAccess). Else every flow entering a
     * specialized call with a whole array would go on through the overwrites in its body.
     *
     * @param array{list<int>, list<int>} $made
     * @param array{int, int} $closed
     * @psalm-mutation-free
     */
    private function isAnywhereInArray(array $made, array $closed): ?bool
    {
        if ($made[self::PROPERTY_FAMILY]) {
            return false;
        }

        if ($made[self::ARRAY_FAMILY]) {
            return $this->isOverwrittenAnywhere($made);
        }

        if ($closed[self::ARRAY_FAMILY] === self::NO_CALL) {
            return true;
        }

        if ($closed[self::ARRAY_FAMILY] === self::FORGOTTEN) {
            return false;
        }

        return null;
    }

    /**
     * The open assignments $open_assignments of a flow anywhere in an array (see isAnywhereInArray()) after it
     * goes through the edge of type $path_type to what the array becomes once its value under a key is replaced:
     * the flow is anywhere in it but under that key. It keeps the overwrite among its open assignments, which a
     * fetch of that key drops it at, and any other fetch closes with the others (see getNextOpenAssignments()).
     * A key overwritten again is kept once, or a loop overwriting it would make new open assignments forever.
     *
     * @psalm-external-mutation-free
     */
    private function addOverwrite(int $open_assignments, int $path_type): int
    {
        [$made, $closed] = $this->open_assignments[$open_assignments];

        if (in_array($path_type, $made[self::ARRAY_FAMILY], true)) {
            return $open_assignments;
        }

        $made[self::ARRAY_FAMILY][] = $path_type;
        self::capMadeOpenAssignments($made, $closed, self::ARRAY_FAMILY);

        return $this->internOpenAssignments($made, $closed, $this->open_assignment_slots[$open_assignments]);
    }

    /**
     * The open assignments of a flow of a body walk with open assignments $open_assignments, in the context of
     * a call entering it with open assignments $call_open_assignments: those of the call, without those the
     * flow closed, and with those it made.
     *
     * @psalm-external-mutation-free
     */
    private function composeOpenAssignments(int $call_open_assignments, int $open_assignments): int
    {
        $key = self::packKey($call_open_assignments, $open_assignments, 32);

        if (isset($this->open_assignment_compositions[$key])) {
            return $this->open_assignment_compositions[$key];
        }

        [$call_made, $call_closed] = $this->open_assignments[$call_open_assignments];
        [$flow_made, $flow_closed] = $this->open_assignments[$open_assignments];
        $made = [[], []];
        $closed = [self::NO_CALL, self::NO_CALL];

        foreach (self::FAMILIES as $family => $_) {
            $count = count($call_made[$family]);
            $flow_closed_count = $flow_closed[$family];

            if ($flow_closed_count === self::FORGOTTEN) {
                $made[$family] = $flow_made[$family];
                $closed[$family] = $call_closed[$family] === self::NO_CALL ? self::NO_CALL : self::FORGOTTEN;
            } elseif ($flow_closed_count <= $count) {
                $call_left = array_slice($call_made[$family], 0, $count - $flow_closed_count);

                // A fetch the flow took anywhere in the array of the call takes it out of the overwrites of the call
                // too (see applyPathType()), as may one of a property of it
                if ($family === self::ARRAY_FAMILY
                    && $call_left
                    && isset($this->overwrite_path_types[$call_left[count($call_left) - 1]])
                    && (($flow_closed_count > 0
                            && isset($this->overwrite_path_types[$call_made[$family][count($call_left)]]))
                        || $flow_closed[self::PROPERTY_FAMILY] > count($call_made[self::PROPERTY_FAMILY]))
                ) {
                    $call_left = [];
                }

                $made[$family] = array_merge($call_left, $flow_made[$family]);
                $closed[$family] = $call_closed[$family];
            } else {
                $made[$family] = $flow_made[$family];
                $closed[$family] = $call_closed[$family] === self::NO_CALL || $call_closed[$family] === self::FORGOTTEN
                    ? $call_closed[$family]
                    : min(self::FORGOTTEN, $call_closed[$family] + $flow_closed_count - $count);
            }

            $made[$family] = array_map(
                fn(int $assignment): int => $assignment < 0
                    ? $this->resolvePutBackAssignment($call_made[$family], $call_closed[$family], -$assignment)
                    : $assignment,
                $made[$family],
            );

            self::capMadeOpenAssignments($made, $closed, $family);
        }

        $flow_slot = $this->open_assignment_slots[$open_assignments];
        $call_slot = $this->open_assignment_slots[$call_open_assignments];

        if ($flow_slot === self::INHERITED_SLOT) {
            $slot = $call_slot;
        } elseif ($flow_slot >= 0) {
            [$foreach_marker, $assignment] = $this->slots[$flow_slot];
            $slot = $assignment < 0
                ? $this->getSlot(
                    $foreach_marker,
                    $this->resolvePutBackAssignment(
                        $call_made[self::ARRAY_FAMILY],
                        $call_closed[self::ARRAY_FAMILY],
                        -$assignment,
                    ),
                )
                : $flow_slot;
        } else {
            $slot = $call_slot === self::INHERITED_SLOT || $call_slot === self::BLOCKED_SLOT
                ? self::BLOCKED_SLOT
                : self::NO_SLOT;
        }

        $result = $this->internOpenAssignments($made, $closed, $slot);
        $this->open_assignment_compositions[$key] = $result;

        return $result;
    }

    /**
     * The open assignments $open_assignments of a flow reaching a node with WIDENING_STATES states: only their
     * innermost open assignment of each expression type, and none of those of the call entering their context
     * known. A fetch only ignores an open assignment the flow knows, so forgetting some only lets the flow go
     * on through more fetches.
     *
     * @psalm-external-mutation-free
     */
    private function widenOpenAssignments(int $open_assignments): int
    {
        if (isset($this->open_assignment_widenings[$open_assignments])) {
            return $this->open_assignment_widenings[$open_assignments];
        }

        [$made, $closed] = $this->open_assignments[$open_assignments];

        foreach (self::FAMILIES as $family => $_) {
            self::capOpenAssignments($made, $closed, $family, 1);

            if ($closed[$family] !== self::NO_CALL) {
                $closed[$family] = self::FORGOTTEN;
            }
        }

        // the slot is that of the innermost ones
        return $this->open_assignment_widenings[$open_assignments] = $this->internOpenAssignments(
            $made,
            $closed,
            $this->open_assignment_slots[$open_assignments],
        );
    }

    /**
     * The open assignments $open_assignments, widened already (see widenOpenAssignments()), of a flow reaching a node
     * with FORGETTING_STATES states: none, those of the call entering their context stay unknown. A fetch only
     * ignores an open assignment the flow knows, so forgetting them all only lets the flow go on through more
     * fetches.
     *
     * @psalm-external-mutation-free
     */
    private function forgetOpenAssignments(int $open_assignments): int
    {
        return $this->open_assignment_forgettings[$open_assignments] ??= $this->internOpenAssignments(
            [[], []],
            $this->open_assignments[$open_assignments][1],
            $this->open_assignment_slots[$open_assignments],
        );
    }

    /**
     * The open assignment at depth $depth of the open assignments of a call, made $call_made and with $call_closed
     * of those of its own call closed (see $open_assignments): as findOpenAssignment() gives it, or the unkeyed array
     * value assignment if the call doesn't know it.
     *
     * @param list<int> $call_made
     * @psalm-external-mutation-free
     */
    private function resolvePutBackAssignment(array $call_made, int $call_closed, int $depth): int
    {
        return self::findOpenAssignment($call_made, $call_closed, $depth)
            ?? $this->getPathTypeId('arrayvalue-assignment');
    }

    /**
     * The open assignment at depth $depth (counting from the innermost) of flows that made $made and closed $closed of
     * those of the call entering their context (see $open_assignments): as a path type id if they made it, as minus its
     * depth in those of the call if it is one of them, or null if there is none or the flows don't know it
     *
     * @param list<int> $made
     * @psalm-pure
     */
    private static function findOpenAssignment(array $made, int $closed, int $depth): ?int
    {
        $count = count($made);

        if ($depth <= $count) {
            return $made[$count - $depth];
        }

        $call_depth = $closed + $depth - $count;

        return $closed === self::NO_CALL || $closed === self::FORGOTTEN || $call_depth >= self::FORGOTTEN
            ? null
            : -$call_depth;
    }

    /**
     * The open assignments of $open_assignments a fetch reachable from $node_id can observe (see
     * computeObservableDepths())
     *
     * @psalm-external-mutation-free
     */
    private function truncateOpenAssignments(int $open_assignments, string $node_id): int
    {
        $depths = $this->observable_depths[$node_id] ?? 0;

        $key = self::packKey($open_assignments, $depths, self::DEPTH_BITS * 2);

        if (isset($this->open_assignment_truncations[$key])) {
            return $this->open_assignment_truncations[$key];
        }

        [$made, $closed] = $this->open_assignments[$open_assignments];

        foreach (self::FAMILIES as $family => $_) {
            $depth = ($depths >> ($family * self::DEPTH_BITS)) & self::DEPTH_MASK;

            // a fetch of a key drops a flow anywhere in an array whichever of its overwrites is of that key (see
            // getNextOpenAssignments())
            if ($depth > 0 && $family === self::ARRAY_FAMILY && $this->isOverwrittenAnywhere($made)) {
                $depth = max($depth, count($made[$family]));
            }

            self::capOpenAssignments($made, $closed, $family, $depth);

            // nor can it observe those of the call below
            if ($depth <= count($made[$family]) && $closed[$family] !== self::NO_CALL) {
                $closed[$family] = self::FORGOTTEN;
            }
        }

        $result = $this->internOpenAssignments($made, $closed, $this->open_assignment_slots[$open_assignments]);
        $this->open_assignment_truncations[$key] = $result;

        return $result;
    }

    /**
     * Records that flows reach node $node_id in context $context with open assignments $open_assignments,
     * keeping $kept and adding $added taints, from state $predecessor (see $state_firsts), seen through
     * the call of state $caller if any: makes that state, or gives it the taints it didn't
     * have, and queues it to be walked if so.
     *
     * @psalm-external-mutation-free
     */
    private function reach(
        string $node_id,
        int $context,
        int $open_assignments,
        int $kept,
        int $added,
        int $predecessor,
        int $path_type,
        int $caller = -1,
    ): void {
        if ($kept === 0 && $added === 0 && !isset($this->taint_adding_reachable[$node_id])) {
            return;
        }

        $is_empty = isset($this->empty_open_assignments[$open_assignments]);

        if (!$is_empty) {
            $open_assignments = $this->truncateOpenAssignments($open_assignments, $node_id);
        }

        $slot = $this->open_assignment_slots[$open_assignments];

        // the edge taken may skip a chain of pass-through nodes (see contractPassThroughNodes())
        if ($slot >= 0
            && $path_type !== -1
            && isset($this->skipped_chains[$from_id = $this->state_nodes[$predecessor]])
            && ($first_id = $this->getSkippedChain($from_id, $node_id)) !== null
        ) {
            $open_assignments = $this->scopeSlotThroughChain($open_assignments, $first_id, $node_id);
            $slot = $this->open_assignment_slots[$open_assignments];
        }

        if ($slot >= 0 || $slot === self::INHERITED_SLOT) {
            $open_assignments = $this->scopeSlot($open_assignments, $slot, $node_id);
        }

        $copied_position = $this->copied_position;

        if (!$is_empty
            && isset($this->state_ids[$node_id])
            && count($this->state_ids[$node_id]) >= self::WIDENING_STATES
        ) {
            $open_assignments = $this->widenOpenAssignments($open_assignments);

            if (count($this->state_ids[$node_id]) >= self::FORGETTING_STATES) {
                $open_assignments = $this->forgetOpenAssignments($open_assignments);
            }
        }

        $key = (($context + 1) << 32) | $open_assignments;
        $id_key = $key ^ ($context + 1);

        $state = $this->state_ids[$node_id][$id_key] ?? null;

        if ($state === null) {
            if ($copied_position !== 0) {
                $this->copy_positions[count($this->state_nodes)] = $copied_position;
                $this->state_copies[$predecessor][count($this->state_nodes)] = true;
            }

            if ($context !== -1
                && ($function_id = $this->getReachingFunction($context)) !== null
                && count($this->call_entries_reaching[$node_id] ?? []) < 2
            ) {
                $this->call_entries_reaching[$node_id][$function_id] = true;
            }

            if ($context !== -1
                && $this->entry_bases[$context] !== $context
                && $this->entry_kinds[$context] === self::ENTRY_CALL
            ) {
                $base = $this->entry_bases[$context];
                $this->filter_state_counts[$base] = ($this->filter_state_counts[$base] ?? 0) + 1;
            }

            $state = count($this->state_nodes);
            $this->state_ids[$node_id][$id_key] = $state;
            $this->state_nodes[] = $node_id;
            $this->state_keys[] = $key;
            $this->state_kept[] = $kept;
            $this->state_added[] = $added;
            $this->state_firsts[] = (($predecessor + 1) << 32) | $this->sequence++;
            $this->state_path_types[] = $path_type;

            if ($caller !== -1) {
                $this->state_links[$state] = $this->getLink($caller, 0);
            }

            $this->queue[] = $state;
            $this->queued[$state] = true;

            return;
        }

        $new_kept = $kept & ~$this->state_kept[$state];
        $new_added = $added & ~$this->state_added[$state];

        if (isset($this->copy_positions[$state])
            && ($copied_position === 0 || ($this->copy_positions[$state] & $copied_position) === 0)
        ) {
            // reached by another flow, or copied for another position too: walked again as such
            if ($copied_position === 0) {
                unset($this->copy_positions[$state]);
            } else {
                $this->copy_positions[$state] |= $copied_position;
                $this->state_copies[$predecessor][$state] = true;
            }

            if (!isset($this->queued[$state])) {
                $this->queue[] = $state;
                $this->queued[$state] = true;
            }
        }

        if ($new_kept === 0 && $new_added === 0) {
            return;
        }

        $this->state_kept[$state] |= $new_kept;
        $this->state_added[$state] |= $new_added;
        $this->later_reaches[$state][] = $predecessor;
        $this->later_reaches[$state][] = $caller === -1 ? 0 : $this->getLink($caller, 0);
        $this->later_reaches[$state][] = $path_type;
        $this->later_reaches[$state][] = $this->sequence++;
        $this->later_reaches[$state][] = $new_kept;
        $this->later_reaches[$state][] = $new_added;

        if (!isset($this->queued[$state])) {
            $this->queue[] = $state;
            $this->queued[$state] = true;
        }
    }

    /**
     * Follows the flows of a state: through the edges of its node, or else out of the body it leaves, and into the
     * body of the call it enters (see $entering_nodes).
     */
    private function walk(int $state): void
    {
        $id = $this->state_nodes[$state];
        $context = ($this->state_keys[$state] >> 32) - 1;
        $outside_of_calls = $this->isOutsideOfCalls($context);
        $has_edges = isset($this->walk_edges[$id]);
        // the function-like of the call it is in, be it past a convergence (see $converged_functions)
        $function_id = $context === -1 ? null : $this->getReachingFunction($context);

        if ($has_edges && $function_id !== null) {
            if (isset($this->shared_state[$id])) {
                // What a specialized call leaves in shared state (see TaintFlowGraph::addSharedState()), any other
                // call may read: the flow leaves the calls there (see leaveCalls()), rather than staying in the call
                // until it reaches an exit of it, which would then only lead back to the call site.
                $this->leaveCalls($state, $id);

                return;
            }

            if (isset($this->closures[$id])
                && !in_array($function_id, $this->closures[$id], true)
            ) {
                // the call only calls the closure, which is held where it was created: past it, the flow isn't in the
                // call anymore
                $this->leaveCalls($state, $id);

                return;
            }

            if (($this->properties_and_globals[$id] ??= DataFlowNode::isPropertyOrGlobal($id))
                && isset($this->impure_entries[$this->entry_bases[$context]])
            ) {
                // What the call of an impure function-like leaves in a property or a global variable, the call
                // making it may read, as the property of an object it made: the flow goes on from it in the context
                // of each call entering the entry (see leaveCalls()). Other calls read it through the exit of
                // another function-like.
                $this->leaveCalls($state, $id, self::LEAVE_TO_CALLERS);

                return;
            }
        }

        if ($has_edges) {
            if (count($this->state_ids[$id]) >= self::CONVERGING_STATES
                && !$this->isRoot($state)
                && ($outside_of_calls
                    || $this->isPastFilterStates($this->entry_bases[$context], $state)
                    || $this->isShared($id))
            ) {
                if ($this->revealHiddenTaints($state) || $this->enterConvergence($state, $id)) {
                    return;
                }
            }

            $this->walkEdges($state, $id);

            if (!isset($this->entering_nodes[$id])) {
                return;
            }
        }

        $row = $this->getRow($id);

        // as through its edges (see walkEdges()), a flow doesn't enter a body or leave one from a node it isn't
        // walked from
        if ($row === null || !$this->isWalkedFrom($row)) {
            return;
        }

        $specialization_key = $this->table->getSpecializationKey($id, $row);

        if ($specialization_key !== null && isset($this->specialized_calls[$specialization_key])) {
            // A specialized node: de-specialize, entering its shared body.
            /** @var string $unspecialized_id */
            $unspecialized_id = $this->table->getUnspecializedId($id, $row);

            if (!isset($this->walk_edges[$unspecialized_id])) {
                return;
            }

            if (isset($this->despecialized_calls[$specialization_key])
                && $outside_of_calls
            ) {
                // Outside of any specialized call, a despecialized call is entered like an unspecialized one: the
                // body is walked in the context of the flow, and it is exited through all of its call sites.
                $this->reach(
                    $unspecialized_id,
                    $context,
                    $this->state_keys[$state] & 0xFFFFFFFF,
                    $this->state_kept[$state],
                    $this->state_added[$state],
                    $state,
                    -1,
                );
            } else {
                $this->enterSpecializedCall($state, $unspecialized_id, $specialization_key);
            }

            return;
        }

        if (!isset($this->specializations[$id])) {
            return;
        }

        // A node with first level specializations (an unspecialized one): leave through all of them outside
        // of any specialized call, else through those of the calls the flow's body was entered through (see
        // addEntryExit()). The call sites of despecialized calls are all exited, keeping the context.
        if ($outside_of_calls && $function_id === null) {
            if (count($this->state_ids[$id]) >= self::CONVERGING_STATES && !$this->isRoot($state)) {
                // like any node many flows reach (see enterConvergence()): else each would leave through all its call
                // sites, a function-like's return reached from many convergences through a property its class sets
                if ($this->revealHiddenTaints($state) || $this->enterConvergence($state, $id)) {
                    return;
                }
            }

            foreach ($this->specializations[$id] as $specialized_id) {
                $this->reach(
                    $specialized_id,
                    $context,
                    $this->state_keys[$state] & 0xFFFFFFFF,
                    $this->state_kept[$state],
                    $this->state_added[$state],
                    $state,
                    -1,
                );
            }

            return;
        }

        if ($outside_of_calls || !$this->isExitOfEntered($id, $this->entry_nodes[$context])) {
            // An exit of another function-like, reached through something the calls share (a property set in one
            // method and read in another, ...): no call entering this walk has its specialization of the exit, so
            // any call to that function-like may return what the flow holds (see leaveCalls()).
            $this->leaveCalls($state, $id);

            return;
        }

        $this->addEntryExit(
            $context,
            $id,
            $this->state_keys[$state] & 0xFFFFFFFF,
            $state,
            $this->state_kept[$state],
            $this->state_added[$state],
        );

        if (isset($this->impure_entries[$this->entry_bases[$context]])) {
            // what one call gives an impure function-like, another call may return: the flow also leaves
            // through all its call sites (see reachCallSites())
            $this->leaveCalls($state, $id, self::LEAVE_THROUGH_CALL_SITES);
        }
    }

    /**
     * Follows every outgoing edge of node $from_id from a state.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function walkEdges(int $state, string $from_id): void
    {
        if (isset($this->unwalked_nodes[$from_id])) {
            return;
        }

        $context = ($this->state_keys[$state] >> 32) - 1;
        $open_assignments = $this->state_keys[$state] & 0xFFFFFFFF;
        $kept = $this->state_kept[$state];
        $added = $this->state_added[$state];

        $input_taints = $this->input_taints;
        $not_input_added = ~($this->input_taints_and_shadows | TaintKind::ENCODED_INPUT);

        $destinations = $this->walk_edges[$from_id];

        foreach (is_string($destinations)
            ? [$destinations => $this->single_edge_paths[$from_id]]
            : $destinations as $to_id => $path
        ) {
            $removed_taints = $path->removed_taints;
            $path_added = $path->added_taints;

            // A path adds the input taints (a decoder giving back what escapes removed) to a flow of input only: a
            // flow of secrets doesn't become user input. A source of input a plugin adds is a source of its own.
            if ((($kept | $added) & $input_taints) === 0) {
                $path_added &= $not_input_added;
            }

            $next_kept = $kept;

            // the flow gets back the taints it has the shadows of (see TaintShadows): in the walk of an entry, what the
            // calls pass it is a taint with its shadow, or neither (see getPassedTaints())
            if ($path->restored_taints !== 0) {
                $next_kept |= TaintShadows::restore($kept & $path->restored_taints);
                $path_added |= TaintShadows::restore($added & $path->restored_taints);
            }

            $next_added = ($added | $path_added) & ~$removed_taints;

            $path_type = $this->path_type_ids[$path->type] ?? $this->getPathTypeId($path->type);

            // What a builtin decodes from a string (see DataFlowGraph::DECODED_TAINTS) has the taints the escapes of
            // the string removed again, but those the call itself removes. It can be an array or an object again,
            // whatever the string's type took away. In the walk of an entry, the taints the calls keep aren't known:
            // any of them may be user input.
            if (isset($this->decoded_taints[$path_type])) {
                // the digits bin2hex() encodes user input as
                $encoded_taint = $this->path_types[$path_type] === DataFlowGraph::HEX_DECODING_PATH_TYPE
                    ? TaintKind::ENCODED_INPUT
                    : 0;

                if ((($next_kept | $next_added)
                    & ~$removed_taints
                    & (($input_taints & ~TaintKind::NUMERIC_ONLY) | $encoded_taint)) !== 0
                ) {
                    $decoded_taints = $this->decoded_taints[$path_type] & $input_taints;
                    $next_added |= ($decoded_taints | TaintShadows::of($decoded_taints) | $encoded_taint)
                        & (~$removed_taints | TaintKind::ARRAY_ONLY);
                }
            }

            $this->takeEdge(
                $context,
                $open_assignments,
                $next_kept & ~$removed_taints,
                $next_added,
                $state,
                $from_id,
                $to_id,
                $path_type,
            );
        }
    }

    /**
     * Takes the edge from $from_id to $to_id of type $path_type with the flows in context $context with open
     * assignments $open_assignments before it, and keeping $kept and adding $added taints past it, from state
     * $predecessor: reports the flow into the sink it reaches if any, and reaches its destination.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function takeEdge(
        int $context,
        int $open_assignments,
        int $kept,
        int $added,
        int $predecessor,
        string $from_id,
        string $to_id,
        int $path_type,
    ): void {
        $next_open_assignments = isset($this->neutral_path_types[$path_type])
            ? $open_assignments
            : $this->open_assignment_transitions[self::packKey($open_assignments, $path_type, 32)]
                ?? $this->getNextOpenAssignments($open_assignments, $path_type);

        if ($next_open_assignments === self::IGNORED) {
            return;
        }

        if ($next_open_assignments === self::OBSERVES_CALL
            && isset($this->array_conversion_path_types[$path_type])
        ) {
            // it goes on for the calls whose innermost open assignment isn't one of an array
            $context = $this->getConditionFilter($context, $this->open_assignments[$open_assignments][1], null)
                ?? $context;
            $next_open_assignments = $open_assignments;
        } elseif ($next_open_assignments === self::OBSERVES_CALL
            && isset($this->overwrite_path_types[$path_type])
        ) {
            // For the calls the flow is anywhere in an array of, it goes on anywhere in it but under the key
            // overwritten (see addOverwrite()). For the others, the overwrite stops it where the innermost open
            // array assignment of the call is one under that key, as a fetch would (see classPassesFetch()), and
            // it goes on as through the plain edge it replaces elsewhere. (An overwrite leads from an array to an
            // array, never into a sink.)
            $closed = $this->open_assignments[$open_assignments][1];

            $anywhere_context = $this->getConditionFilter($context, $closed, true);

            if ($anywhere_context !== null) {
                $this->reach(
                    $to_id,
                    $anywhere_context,
                    $this->addOverwrite($open_assignments, $path_type),
                    $kept,
                    $added,
                    $predecessor,
                    $path_type,
                );
            }

            $context = $this->getConditionFilter($context, $closed, false);

            if ($context === null) {
                return;
            }

            $overwritten_key = (string) $this->path_type_effects[$path_type][1];
            $depth = $closed[self::ARRAY_FAMILY] + 1;
            $passes = self::factPassesFetch(
                $this->entry_facts[$context][self::getPosition(self::ARRAY_FAMILY, $depth)] ?? null,
                $overwritten_key,
            );

            if ($passes === false) {
                return;
            }

            if ($passes === null) {
                $context = $this->getFilter($context, self::ARRAY_FAMILY, $depth, $overwritten_key);
            }

            $next_open_assignments = $open_assignments;
        } elseif ($next_open_assignments === self::OBSERVES_CALL) {
            // it goes on for the calls whose open assignment it doesn't ignore
            [$observed_family, $observed_key] = $this->path_type_effects[$path_type];
            $observed_key ??= '';
            $depth = $this->getObservedCallDepth($open_assignments, $observed_family);
            $passes = self::factPassesFetch(
                $this->entry_facts[$context][self::getPosition($observed_family, $depth)] ?? null,
                $observed_key,
            );

            if ($passes === false) {
                return;
            }

            if ($passes === null) {
                $context = $this->getFilter($context, $observed_family, $depth, $observed_key);
            }

            $next_open_assignments = $this->applyPathType($open_assignments, $path_type);
        }

        // a flow is reported at its sink, or else at the node it reaches the sink from: a plugin can connect a node
        // without a location to a sink
        if (isset($this->sinks[$to_id])
            && ($this->hasLocation($from_id) || $this->table->hasLocation($this->sinks[$to_id]))
        ) {
            $sink_taints = $this->sink_taints[$to_id];

            if ((($kept | $added) & $sink_taints) !== 0) {
                if ($context === -1) {
                    $this->reportFlow($to_id, $predecessor, -1, 0, $added & $sink_taints);
                } else {
                    $this->addSink($context, $to_id, $from_id, $predecessor, 0, $kept, $added);
                }
            }
        }

        $this->reach($to_id, $context, $next_open_assignments, $kept, $added, $predecessor, $path_type);
    }

    /**
     * Whether the flows of state $state, in the walk of $entry, converge for being past MAX_FILTER_STATES. Those that
     * still know the open assignments of their call don't: a fetch would take in the convergence what it ignores for
     * them. They forget them in a node reached in more states (see widenOpenAssignments()). A convergence leaves
     * through all the call sites of the exits it reaches (see enterConvergence()), but the flows of a call through that
     * call only: they don't converge where they can still reach an exit. The calls of an impure function-like get what
     * the others leave with anyway (see reachCallSites()).
     *
     * @psalm-external-mutation-free
     */
    private function isPastFilterStates(int $entry, int $state): bool
    {
        if (($this->filter_state_counts[$entry] ?? 0) <= self::MAX_FILTER_STATES) {
            return false;
        }

        foreach ($this->open_assignments[$this->state_keys[$state] & 0xFFFFFFFF][1] as $closed) {
            if ($closed !== self::NO_CALL && $closed !== self::FORGOTTEN) {
                return false;
            }
        }

        if (!isset($this->impure_entries[$entry])) {
            $this->nodes_leading_to_exits[$entry] ??= $this->getNodesLeadingToExits($this->entry_nodes[$entry]);

            if (isset($this->nodes_leading_to_exits[$entry][$this->state_nodes[$state]])) {
                return false;
            }
        }

        Perf\Collector::cap('taint.filter_states');

        return true;
    }

    /**
     * The nodes a flow can go from to an exit of the function-like of node $entered_id, whichever call it goes through
     *
     * @return array<string, true>
     * @psalm-external-mutation-free
     */
    private function getNodesLeadingToExits(string $entered_id): array
    {
        if ($this->reverse_edges === []) {
            foreach ($this->walk_edges as $from_id => $destinations) {
                foreach (is_string($destinations) ? [$destinations => true] : $destinations as $to_id => $_) {
                    if (!isset($this->reverse_edges[$to_id])) {
                        $this->reverse_edges[$to_id] = $from_id;
                    } elseif (is_string($this->reverse_edges[$to_id])) {
                        $this->reverse_edges[$to_id] = [$this->reverse_edges[$to_id], $from_id];
                    } else {
                        $this->reverse_edges[$to_id][] = $from_id;
                    }
                }
            }
        }

        $leading = [];
        $queue = [];

        foreach ($this->getExitsOfEntered($entered_id) as $id => $_) {
            $leading[$id] = true;
            $queue[] = $id;
        }

        while ($queue) {
            $id = array_pop($queue);

            foreach ((array) ($this->reverse_edges[$id] ?? []) as $from_id) {
                if (!isset($leading[$from_id])) {
                    $leading[$from_id] = true;
                    $queue[] = $from_id;
                }
            }

            foreach ((array) ($this->specialization_links[$id] ?? []) as $linked_id) {
                if (!isset($leading[$linked_id])) {
                    $leading[$linked_id] = true;
                    $queue[] = $linked_id;
                }
            }
        }

        return $leading;
    }

    /**
     * Whether the walks of the entries of several function-likes reach node $id, or it has no location (see
     * enterConvergence()): any call may read what another leaves there
     *
     * @psalm-external-mutation-free
     */
    private function isShared(string $id): bool
    {
        return count($this->call_entries_reaching[$id] ?? []) > 1 || !$this->hasLocation($id);
    }

    /**
     * Whether the node of id $id is known and has a location
     *
     * @psalm-external-mutation-free
     */
    private function hasLocation(string $id): bool
    {
        $row = $this->getRow($id);

        return $row !== null && $this->table->hasLocation($row);
    }

    /**
     * The row (see NodeTable) of the node of id $id. An unspecialized node whose edges a flow takes past a
     * specialized node may not be registered: it has the label and location of the specialized nodes, which are
     * those of their unspecialized base.
     *
     * @psalm-external-mutation-free
     */
    private function getRow(string $id): string|DataFlowNode|null
    {
        if (isset($this->nodes[$id])) {
            return $this->nodes[$id];
        }

        if (isset($this->sources[$id])) {
            return $this->sources[$id];
        }

        if (!array_key_exists($id, $this->derived_nodes)) {
            $this->derived_nodes[$id] = null;

            // the same one whichever order the analysis of the files added them in
            $linked_ids = (array) ($this->specialization_links[$id] ?? []);
            sort($linked_ids, SORT_STRING);

            foreach ($linked_ids as $linked_id) {
                $linked = $this->nodes[$linked_id] ?? $this->sources[$linked_id] ?? null;

                if ($linked !== null) {
                    $this->derived_nodes[$id] = $this->table->withoutSpecialization($id, $linked);

                    break;
                }
            }
        }

        return $this->derived_nodes[$id];
    }

    /**
     * Whether the resolution follows the flows from a node: not from those in project files where tainted
     * input isn't reported.
     */
    private function isWalkedFrom(string|DataFlowNode $row): bool
    {
        $file_path = $this->table->getFilePath($row);

        if ($file_path === null) {
            return true;
        }

        $this->unwalked_files[$file_path] ??= $this->project_analyzer->canReportIssues($file_path)
            && !$this->config->reportIssueInFile('TaintedInput', $file_path);

        return !$this->unwalked_files[$file_path];
    }

    /**
     * The shadows (see TaintShadows) some flows of state $state have without their taints: a place in a string removed
     * those taints. The walk of an entry is shared by the flows entering it, with their taints relative to theirs (see
     * $state_kept), so those differing by that enter their own (see getEntry()).
     *
     * A call entering the context of the state passes it each taint with its shadow, or neither (see
     * getPassedTaints()). So a shadow the state keeps comes with its taint if the state keeps or adds that, and one it
     * adds only if it adds the taint: with $certain, leaves out those the state keeps the taint of, which are hidden
     * for some calls only.
     *
     * @psalm-mutation-free
     */
    private function getHiddenShadows(int $state, bool $certain): int
    {
        $kept = $this->state_kept[$state];
        $added = $this->state_added[$state];
        $hidden = ($kept | $added) & TaintShadows::ALL & ~TaintShadows::of($kept | $added);

        return $certain ? $hidden : $hidden | ($added & TaintShadows::ALL & ~TaintShadows::of($added));
    }

    /**
     * Where many flows converge (see enterConvergence()), one that a place in a string removed taints of, keeping
     * their shadows (see getHiddenShadows()), gets them back first: a convergence for each set of hidden taints would
     * walk what is reachable from there again for each. The state is reached again with them. Returns whether it was.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function revealHiddenTaints(int $state): bool
    {
        if ($this->getHiddenShadows($state, false) === 0) {
            return false;
        }

        $kept = $this->state_kept[$state];
        $added = $this->state_added[$state];

        $this->reach(
            $this->state_nodes[$state],
            ($this->state_keys[$state] >> 32) - 1,
            $this->state_keys[$state] & 0xFFFFFFFF,
            $kept | TaintShadows::restore($kept),
            $added | TaintShadows::restore($added),
            $state,
            $this->getPathTypeId('='),
        );

        return true;
    }

    /**
     * What a call having taints $taints passes to the walk of entry $entry. A taint the entry hides is one the call
     * doesn't have, and gets back there if it has its shadow: the walk starts without it (see getEntry()) and keeps it
     * once it is given back, as the taint of a call having the shadow. So a call having neither, as an escape removed
     * both, doesn't get it.
     *
     * @psalm-mutation-free
     */
    private function getPassedTaints(int $entry, int $taints): int
    {
        $hidden = $this->entry_hidden[$this->entry_bases[$entry]] ?? 0;

        return $hidden === 0
            ? $taints
            : ($taints & ~TaintShadows::restore($hidden)) | TaintShadows::restore($taints & $hidden);
    }

    /**
     * The taint of a call that $taint of the walk of entry $entry is one it passes to it (see getPassedTaints())
     *
     * @psalm-mutation-free
     */
    private function getPassedFrom(int $entry, int $taint): int
    {
        $shadows = ($this->entry_hidden[$this->entry_bases[$entry]] ?? 0) & TaintShadows::of($taint);

        // the lowest one: a call having another has it too
        return $shadows === 0 ? $taint : $shadows & -$shadows;
    }

    /**
     * A flow enters the shared body of a specialized function-like through the specialized node of state
     * $caller of the call identified by $specialization_key.
     *
     * Only the entry nodes of such a body are specialized: all of its inner nodes are shared by every call.
     * So the body is walked once per entry -- the unspecialized node entered -- with the states of that walk
     * carrying the entry as their context, and their taints and open assignments relative to those of the
     * call. What the walk reaches depends on the call: an exit back to the call site (addEntryExit()) as well
     * as a sink (addSink()), inside the body or past it, and a fetch of an open assignment of the call
     * (getFilter()). So it is recorded against the entry and applied to each call entering it, including
     * calls that arrive after the walk, and calls that get more taints after: those are not walked again, the
     * recorded outcomes are replayed for them instead.
     *
     * This keeps the resolution context-sensitive for specialized calls, however many rounds apart their
     * flows arrive, while the states stay bounded by the number of entries rather than by the number of
     * calls or call chains.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function enterSpecializedCall(int $caller, string $unspecialized_id, string $specialization_key): void
    {
        $hidden = $this->getHiddenShadows($caller, true);
        $partly_hidden = $this->getHiddenShadows($caller, false);

        // a taint hidden for some of the flows only: they enter the walk hiding it, and the others the one that doesn't
        foreach ($hidden === $partly_hidden ? [$hidden] : [$hidden, $partly_hidden] as $hidden_shadows) {
            $this->addEntryCaller(
                $this->getEntry(
                    $unspecialized_id,
                    self::ENTRY_CALL,
                    $caller,
                    self::CALL_OPEN_ASSIGNMENTS,
                    $hidden_shadows,
                ),
                $caller,
                $specialization_key,
                isset($this->copy_positions[$caller]),
            );
        }
    }

    /**
     * Flows reach node $id in many states: with many open assignments, or in many contexts (e.g. a parameter
     * of a function called with many different arrays, or a property set from many places). Where they go
     * from there depends on their open assignments only through the fetches observing them (see
     * getFilter()), and the sinks they reach report their taints: like the body of a specialized call, it is
     * walked once, relative to them, as a convergence entered by the flows of state $caller and the others.
     *
     * The taints of a convergence's flows are the union of those of the flows entering it: whether a taint
     * reaches a sink doesn't depend on the others (see addSink()). The flows of a convergence can
     * enter another one, which then gets their taints, past those of the flows entering the first one.
     *
     * The exits a convergence reaches lead to all their call sites, as outside of any specialized call (see
     * walk()). Flows in specialized calls only converge at a node the walks of the entries of several
     * function-likes reach, or one without a location (a property, ...): there, a value is shared by the calls,
     * and any call reading it may return it, so the call site each flow was entered through doesn't matter
     * anymore. (The filters of an entry share its node, so a property only their walks reach would otherwise be
     * walked in each of them, with all that its value reaches.) The entries of the parameters of one function-like
     * all reach the nodes of its body, but each call has its own: a flow entered through one call leaves through
     * that call only.
     *
     * Returns whether they converge: not those of a filter of that convergence.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function enterConvergence(int $caller, string $id): bool
    {
        $entry = $this->getEntry(
            $id,
            self::ENTRY_CONVERGENCE,
            $caller,
            $this->getConvergenceOpenAssignments($caller, $id),
            0,
        );
        $context = ($this->state_keys[$caller] >> 32) - 1;

        // a filter of the convergence goes on from its start (see dependOnClass())
        if ($context !== -1 && $context !== $entry && $this->entry_bases[$context] === $entry) {
            return false;
        }

        if ($context !== -1
            && ($function_id = $this->getReachingFunction($context)) !== null
            && !$this->isShared($id)
        ) {
            $this->converged_functions[$entry] = $function_id;
        }

        // The state a copy was made of may have been walked before the flows converged at the node: the copy then
        // enters the convergence alone, as a call.
        $copied = ($this->state_firsts[$caller] >> 32) - 1;
        $as_copy = isset($this->copy_positions[$caller])
            && (isset($this->entry_callers[($entry << 32) | ($copied ^ $entry)])
                || isset($this->entry_copy_versions[$entry][$copied]));

        $this->addEntryCaller($entry, $caller, null, $as_copy);

        return true;
    }

    /**
     * The function-like whose call the walk of context $context is the one of, if any (see $converged_functions)
     *
     * @psalm-mutation-free
     */
    private function getReachingFunction(int $context): ?string
    {
        $base = $this->entry_bases[$context];

        return $this->entry_functions[$base] ?? $this->converged_functions[$base] ?? null;
    }

    /**
     * The open assignments the walk of the convergence of node $id for the flows of state $caller starts with:
     * those of its innermost open assignment of each expression type, so that the flows with different ones
     * don't share it.
     *
     * The flows converging at a node often differ by little more: e.g. the values of the properties of an
     * object, each assigned to its own array key, converge at the array of all of them. A fetch past the
     * convergence ignores all of them but one there, and in any convergence their flows enter later on, where
     * the open assignments of the flows entering it are only known through those of the flows entering the
     * first one (see getAssignmentClass()). Past MAX_CONVERGENCE_KEYS of them at a node, the flows share a
     * convergence that knows only the class of their innermost array assignment (see
     * getConvergenceOpenAssignmentClass()).
     *
     * @psalm-external-mutation-free
     */
    private function getConvergenceOpenAssignments(int $caller, string $id): int
    {
        $caller_open_assignments = $this->state_keys[$caller] & 0xFFFFFFFF;

        if (!isset($this->convergence_starts[$caller_open_assignments])) {
            [$made] = $this->open_assignments[$caller_open_assignments];
            $slot = $this->open_assignment_slots[$caller_open_assignments];
            $innermost_made = [[], []];
            $closed = [0, 0];

            foreach (self::FAMILIES as $family => $_) {
                $innermost = array_slice($made[$family], -1);

                // one of the call put back is not one the convergence knows
                if ($innermost !== [] && $innermost[0] >= 0) {
                    $innermost_made[$family] = $innermost;
                    $closed[$family] = 1;
                }
            }

            // the walk of a convergence isn't composed with its callers: it can't inherit their slot
            $this->convergence_starts[$caller_open_assignments] = $this->internOpenAssignments(
                $innermost_made,
                $closed,
                $slot >= 0 && $this->slots[$slot][1] >= 0 ? $slot : self::NO_SLOT,
            );
        }

        $known = $this->convergence_starts[$caller_open_assignments];
        $open_assignments = $this->truncateOpenAssignments($known, $id);

        if (!isset($this->convergence_open_assignments[$id][$open_assignments])) {
            if (count($this->convergence_open_assignments[$id] ?? []) >= self::MAX_CONVERGENCE_KEYS) {
                Perf\Collector::cap('taint.convergence_keys');

                return $this->getConvergenceOpenAssignmentClass($this->open_assignments[$known][0], $id);
            }

            $this->convergence_open_assignments[$id][$open_assignments] = true;
        }

        return $open_assignments;
    }

    /**
     * The open assignments the walk of the convergence of node $id starts with for flows with innermost open
     * assignments $known, past MAX_CONVERGENCE_KEYS of them: a value assigned under a key becomes one under a key
     * not known (UNKEYED_VALUE_CLASS), which a fetch of a value under any key takes but a fetch of a key doesn't, as
     * the flows did; an assignment of a key or a serialization stays, and the others are forgotten. E.g. the arrays
     * of many call sites, each with its own keys, converge at a property: a fetch of their keys doesn't take
     * their values, nor one of their values their keys. There are only a few such convergences at a node.
     *
     * @param array{list<int>, list<int>} $known
     * @psalm-external-mutation-free
     */
    private function getConvergenceOpenAssignmentClass(array $known, string $id): int
    {
        $array_assignments = [];

        foreach ($known[self::ARRAY_FAMILY] as $assignment) {
            $class = $this->getClass($assignment, self::ARRAY_FAMILY);

            if ($class === self::KEY_CLASS || $class === self::SERIALIZATION_CLASS) {
                $array_assignments[] = $assignment;
            } elseif ($class !== '') {
                $array_assignments[] = $this->getPathTypeId('arrayvalue-assignment');
            }
        }

        if ($array_assignments === []) {
            return self::CALL_OPEN_ASSIGNMENTS;
        }

        return $this->truncateOpenAssignments(
            $this->internOpenAssignments(
                [$array_assignments, []],
                [count($array_assignments), 0],
            ),
            $id,
        );
    }

    /**
     * The flows of state $state, in the walk of an entry, reached node $id, shared state, a property or a global
     * variable written by the call of an impure function-like, or an exit of another function-like, which any call
     * may read or return: they go on from it outside of any call, with the taints
     * of all the calls entering the entry that they keep (see getUnionTaints()), and again with those the entry
     * gets later (see addEntryTaints()). They know the open assignments they made, not those of the calls: a fetch
     * only ignores an open assignment the flow knows, so forgetting some only lets the flow go on through more
     * fetches.
     *
     * Leaving through each call entering the entry instead, as an exit of the entry the call is made in, up to one
     * outside of any call (see exitThroughCaller()), would keep the taints of each call, but costs the product of
     * the calls and of the open assignments of the flows of each walk on the way: a constructor called from
     * thousands of places, setting a property the getters of its class return, would leave through all of them
     * with each getter's return.
     *
     * With self::LEAVE_THROUGH_CALL_SITES, $id is an exit of the impure function-like the entry is a call of: the
     * flows leave through its call sites (see reachCallSites()). With self::LEAVE_TO_CALLERS, they go on from it in
     * the context of each call entering the entry, once per context (see getLeavingContext()).
     *
     * @param self::LEAVE_* $mode
     * @psalm-external-mutation-free
     */
    private function leaveCalls(int $state, string $id, int $mode = self::LEAVE_OUTSIDE): void
    {
        [$made] = $this->open_assignments[$this->state_keys[$state] & 0xFFFFFFFF];

        foreach ($made as $family => $assignments) {
            // one of the call put back (see applyPathType()) is one of those of the calls, which it forgets
            $made[$family] = array_values(
                array_filter($assignments, static fn(int $assignment): bool => $assignment >= 0),
            );
        }

        // the element slot too: the slot of a loop of the entry doesn't hold past shared state or another
        // function-like's exit (see scopeSlot())
        $open_assignments = $this->internOpenAssignments($made, [self::NO_CALL, self::NO_CALL]);
        $context = (($this->state_keys[$state] >> 32) - 1);
        $this->entry_leaving_states[$context][$state] = [$id, $open_assignments, $mode];

        $this->goOnFromLeft($state, $id, $open_assignments, $mode);
    }

    /**
     * The flows of state $state, which left the calls entering their entry at node $id (see leaveCalls()), go on from
     * it with open assignments $open_assignments and the taints those calls have now
     *
     * @param self::LEAVE_* $mode
     * @psalm-external-mutation-free
     */
    private function goOnFromLeft(int $state, string $id, int $open_assignments, int $mode): void
    {
        if ($mode === self::LEAVE_THROUGH_CALL_SITES) {
            $this->reachCallSites($state, $id, $open_assignments);
        } elseif ($mode === self::LEAVE_TO_CALLERS) {
            $taints = $this->getUnionTaints($state);
            $context = ($this->state_keys[$state] >> 32) - 1;

            foreach ($this->entry_caller_contexts[$context] ?? [] as $caller_context => $caller) {
                $this->reach($id, $caller_context, $open_assignments, 0, $taints, $state, -1, $caller);
            }
        } else {
            $this->reach($id, -1, $open_assignments, 0, $this->getUnionTaints($state), $state, -1);
        }
    }

    /**
     * The context flows leaving the calls into context $context go on in (see leaveCalls()): outside of any call
     * if it is the walk of an impure function-like, which would leave the calls again at the first property or
     * global variable it reaches
     *
     * @psalm-mutation-free
     */
    private function getLeavingContext(int $context): int
    {
        return $this->isOutsideOfCalls($context)
            || isset($this->impure_entries[$this->entry_bases[$context]])
            ? -1
            : $context;
    }

    /**
     * The flows of state $state reached exit $id of the impure function-like their entry is a call of: they go on
     * from each call site of the exit outside of any call. A call site entering the entry gets the taints of the
     * calls entering it through the other sites only: its own come back to it through the entry (see
     * addEntryExit()), and going on from it outside of any call would give them to all the calls of the
     * function-like it is in.
     *
     * @psalm-external-mutation-free
     */
    private function reachCallSites(int $state, string $id, int $open_assignments): void
    {
        $site_taints = $this->entry_site_taints[(($this->state_keys[$state] >> 32) - 1)] ?? [];

        // what the calls through the sites before and after each one have
        $before = [];
        $after = [];
        $taints = 0;

        foreach ($site_taints as $specialization_key => $caller_taints) {
            $before[$specialization_key] = $taints;
            $taints |= $caller_taints;
        }

        $taints = 0;

        foreach (array_reverse($site_taints, true) as $specialization_key => $caller_taints) {
            $after[$specialization_key] = $taints;
            $taints |= $caller_taints;
        }

        $kept = $this->state_kept[$state];
        $added = $this->state_added[$state];
        $union_taints = $this->getUnionTaints($state);

        foreach ($this->specializations[$id] as $specialization_key => $specialized_id) {
            if (isset($site_taints[$specialization_key])) {
                $other_taints = $before[$specialization_key] | $after[$specialization_key];
                $taints = ($other_taints & $kept) | $this->getTaintsAddedTo($other_taints, $added);
            } else {
                $taints = $union_taints;
            }

            if ($taints !== 0) {
                $this->reach($specialized_id, -1, $open_assignments, 0, $taints, $state, -1);
            }
        }
    }

    /**
     * Whether the flows in context $context are outside of any specialized call: then an exit leads to all
     * the call sites (see walk()).
     *
     * @psalm-mutation-free
     */
    private function isOutsideOfCalls(int $context): bool
    {
        return $context === -1 || $this->entry_kinds[$context] === self::ENTRY_CONVERGENCE;
    }

    /**
     * Whether state $state is the root of the walk of its context
     *
     * @psalm-mutation-free
     */
    private function isRoot(int $state): bool
    {
        $context = ($this->state_keys[$state] >> 32) - 1;

        return $context !== -1 && $this->entry_roots[$context] === $state;
    }

    /**
     * The entry of kind $kind for the node $id whose walk starts with open assignments $open_assignments,
     * made if needed with $caller as the first call entering it
     *
     * @param self::ENTRY_* $kind
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getEntry(
        string $id,
        int $kind,
        int $caller,
        int $open_assignments,
        int $hidden,
    ): int {
        // a convergence hides no shadows
        $entry_key = $kind === self::ENTRY_CONVERGENCE
            ? ($open_assignments << 32) | ($this->node_numbers[$id] ??= count($this->node_numbers))
            : $id . ' ' . $open_assignments . ' ' . $hidden;

        if (isset($this->entry_ids[$entry_key])) {
            return $this->entry_ids[$entry_key];
        }

        $entry = $this->addEntry($id, $kind, []);
        $this->entry_ids[$entry_key] = $entry;

        if ($hidden !== 0) {
            $this->entry_hidden[$entry] = $hidden;
        }

        $this->entry_roots[$entry] = count($this->state_nodes);

        if ($kind === self::ENTRY_CALL) {
            $function_id = DataFlowNode::getFunctionLikeOfArgument($id) ?? $id;
            $this->entry_functions[$entry] = $function_id;

            if (isset($this->impure_functions[DataFlowNode::getMethodOfBody($function_id)])) {
                $this->impure_entries[$entry] = true;
            }
        }

        $this->reach(
            $id,
            $entry,
            $open_assignments,
            self::ALL_TAINTS & ~TaintShadows::restore($hidden),
            0,
            $caller,
            -1,
        );

        return $entry;
    }

    /**
     * Whether the walks of entry $entry are split by the class of the open assignments of the calls entering
     * it (see dependOnClass()). Those of an entry are, and those of a filter knowing a single fact (e.g. the
     * key of the property its walk read) too: each of its walks only observes that one so far, so splitting
     * them by the class of another one (e.g. the key of the array that property holds, fetched further on)
     * multiplies them by the classes of that one at most. A filter knowing more isn't split by class: that
     * would make a walk for every combination of classes of all the open assignments the walks observe. A
     * fetch in the walk of a call it makes is told apart in it by whether it ignores the open assignment
     * only (see passesFetch()). Nor is a filter of an entry with MAX_FILTERS filters already (filters by class
     * included): past those, its fetches ask per key too, and take everything (see getFilter()).
     *
     * @psalm-mutation-free
     */
    private function tracksClasses(int $entry): bool
    {
        if ($this->entry_bases[$entry] === $entry) {
            return true;
        }

        if (count($this->entry_facts[$entry] ?? []) > self::MAX_TRACKING_FILTER_FACTS) {
            Perf\Collector::cap('taint.tracking_filter_facts');

            return false;
        }

        return ($this->entry_filter_counts[$this->entry_bases[$entry]] ?? 0) < self::MAX_FILTERS;
    }

    /**
     * @param self::ENTRY_* $kind
     * @param array<int, array{?string, array<string, true>}> $facts
     * @param array<string, bool> $conditions
     * @psalm-external-mutation-free
     */
    private function addEntry(string $id, int $kind, array $facts, ?int $base = null, array $conditions = []): int
    {
        if ($base !== null) {
            // A filter is the walks of its base for the calls agreeing with its facts, and meeting its conditions,
            // whatever the order it got them in: it is shared by the filters it is a filter of (its walk is the
            // union of the walks they continue in it, each for calls it holds).
            ksort($facts);
            ksort($conditions, SORT_STRING);
            $filter_key = (string) $base;

            foreach ($conditions as $condition => $met) {
                $filter_key .= "\2" . $condition . ($met ? '' : ' not');
            }

            foreach ($facts as $position => [$class, $passed_keys]) {
                ksort($passed_keys, SORT_STRING);
                $facts[$position] = [$class, $passed_keys];
                $filter_key .= "\0" . $position . ($class === null ? '' : '=' . $class);

                foreach ($passed_keys as $passed_key => $_) {
                    $filter_key .= "\1" . $passed_key;
                }
            }

            if (isset($this->filter_ids[$filter_key])) {
                return $this->filter_ids[$filter_key];
            }

            $this->filter_ids[$filter_key] = count($this->entry_nodes);
        }

        $entry = count($this->entry_nodes);
        $this->entry_bases[] = $base ?? $entry;

        if ($conditions !== []) {
            $this->entry_conditions[$entry] = $conditions;
        }

        if ($base !== null) {
            $this->entry_filter_counts[$base] = ($this->entry_filter_counts[$base] ?? 0) + 1;
        }

        $this->entry_nodes[] = $id;
        $this->entry_kinds[] = $kind;

        if ($facts !== []) {
            $this->entry_facts[$entry] = $facts;
        }

        $this->entry_caller_states[] = '';
        $this->entry_roots[] = null;
        $this->entry_taints[] = null;
        $this->entry_taint_callers[] = '';
        $this->entry_taint_dependents[] = '';
        $this->entry_first_caller_times[] = null;
        $this->entry_first_callers[] = null;

        return $entry;
    }

    /**
     * Makes the call of state $caller one entering $entry, and the filters of $entry it belongs to (see
     * getFilter() and dependOnClass()), and applies to it what their walks reached. A copy of a call (see
     * copyToFilter()) enters $entry $as_copy: the walk of the entry is the same for it as for the call it copies,
     * only the filters for the positions it was copied for differ.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addEntryCaller(
        int $entry,
        int $caller,
        ?string $specialization_key,
        bool $as_copy = false,
    ): void {
        // A filter is one of each filter it is a filter of (see addEntry()): a call enters it through each of them.
        // What it gets only depends on its taints, and for a copy on the positions it was copied for: what the walks
        // of an entry reach later is applied to the calls entering it then.
        $version = $this->countLaterReaches($caller);

        if ($as_copy) {
            $version = ($version << 16) | ($this->copy_positions[$caller] ?? 0);

            if (($this->entry_copy_versions[$entry][$caller] ?? null) === $version) {
                return;
            }

            $this->entry_copy_versions[$entry][$caller] = $version;
            $this->enterFilters($entry, $caller, $specialization_key, true);

            return;
        }

        $previous = $this->entry_callers[($entry << 32) | ($caller ^ $entry)] ?? null;

        if ($previous !== null && ($previous & 0xFF) === $version) {
            return;
        }

        if ($specialization_key === null) {
            $specialization_key_id = 0;
        } elseif (isset($this->specialization_key_ids[$specialization_key])) {
            $specialization_key_id = $this->specialization_key_ids[$specialization_key];
        } else {
            $specialization_key_id = count($this->specialization_keys);
            $this->specialization_key_ids[$specialization_key] = $specialization_key_id;
            $this->specialization_keys[] = $specialization_key;
        }

        $this->entry_callers[($entry << 32) | ($caller ^ $entry)] = ($specialization_key_id << 8) | $version;
        if (!isset($this->entry_first_caller_times[$entry])) {
            $this->entry_first_caller_times[$entry] = $this->sequence++;
            $this->entry_first_callers[$entry] = $caller;
        }

        if ($previous === null) {
            $this->entry_caller_states[$entry] .= pack('V', $caller);
            $caller_context = ($this->state_keys[$caller] >> 32) - 1;

            if ($caller_context !== -1) {
                $this->entry_taint_dependents[$caller_context] .= pack('V2', $caller, $entry);
            }
        }

        $this->addEntryTaints($entry, $caller);

        if ($this->entry_kinds[$entry] === self::ENTRY_CALL && isset($this->entry_sinks[$entry])) {
            $sinks = $this->entry_sinks[$entry];
            $sink_taints = $this->getSinkCallerTaints($entry, $caller);

            // a call standing for no other only gets the sinks replayed through every call
            foreach ($sink_taints !== 0 ? $sinks : $this->entry_unshared_sinks[$entry] ?? [] as $sink_key => $_) {
                [$sink_id, , $sink_added, $reaches] = $sinks[$sink_key];
                $sink_added |= $sink_taints | $this->sink_taints[$sink_id] & self::OVERLAPPING_TAINTS;

                foreach ($reaches as [$state, $link, $kept, $added]) {
                    $kept &= $sink_added | $this->state_added[$state];
                    $this->addSinkThroughCaller($entry, $sink_id, $state, $link, $kept, $added, $caller);
                }
            }
        }

        foreach ($this->entry_exits[$entry] ?? [] as [$exit_id, $open_assignments, , , $reaches]) {
            foreach ($reaches as [$state, $kept, $added]) {
                $this->exitThroughCaller(
                    $entry,
                    $exit_id,
                    $open_assignments,
                    $state,
                    $kept,
                    $added,
                    $caller,
                    $specialization_key,
                );
            }
        }

        $this->enterFilters($entry, $caller, $specialization_key, false);
    }

    /**
     * Makes the call of state $caller entering $entry, or its copy if $as_copy (see addEntryCaller()), one entering the
     * filters of $entry it belongs to
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function enterFilters(int $entry, int $caller, ?string $specialization_key, bool $as_copy): void
    {
        foreach ($this->entry_filters[$entry] ?? [] as [$filter, $family, $depth, $fetched_key]) {
            if ($as_copy) {
                $this->addFilterCopy($filter, $family, $depth, $fetched_key, $caller, $specialization_key);
            } elseif ($this->passesFetch($caller, $family, $depth, $fetched_key, self::CONVERGENCE_LEVELS) === true) {
                $this->addEntryCaller($filter, $caller, $specialization_key);
            }
        }

        foreach ($this->entry_condition_filters[$entry] ?? [] as [$filter, $closed, $anywhere]) {
            if ($this->meetsCondition($caller, $closed, $anywhere)) {
                $this->addEntryCaller($filter, $caller, $specialization_key, $as_copy);
            }
        }

        foreach ($this->entry_class_filters[$entry] ?? [] as $position => $_) {
            $this->addClassFilterCaller($entry, $position, $caller, $specialization_key, $as_copy);
        }
    }

    /**
     * The states of the calls entering $entry, in the order they first did
     *
     * @return array<int, int>
     * @psalm-mutation-free
     */
    private function getCallerStates(int $entry): array
    {
        $states = unpack('V*', $this->entry_caller_states[$entry]);

        return $states;
    }

    /**
     * The specialization key of the call of state $caller entering $entry (see $entry_callers)
     *
     * @psalm-mutation-free
     */
    private function getSpecializationKey(int $entry, int $caller): ?string
    {
        return $this->specialization_keys[($this->entry_callers[($entry << 32) | ($caller ^ $entry)] ?? 0) >> 8];
    }

    /**
     * The filter of $entry for the calls whose open assignment of type $family at depth $depth (counting
     * from the innermost) a fetch of key $fetched_key doesn't ignore (see getNextOpenAssignments()), made if
     * needed.
     *
     * A fetch in a walk of $entry observed that open assignment, which the walk doesn't know: the flow goes
     * on in the filter, the context of the walks for the calls the fetch doesn't ignore, which only they
     * enter. Past the fetch, the open assignments of the flow are the same whatever the open assignment it
     * observed was: a fetch of a given key closes it, and an array key fetch leaves it unknown. So a filter
     * is shared by all the calls passing it.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getFilter(int $entry, int $family, int $depth, string $fetched_key): int
    {
        $filter_key = $family . ' ' . $depth . ' ' . $fetched_key;

        if (isset($this->entry_filters[$entry][$filter_key])) {
            return $this->entry_filters[$entry][$filter_key][0];
        }

        if (($this->entry_filter_counts[$this->entry_bases[$entry]] ?? 0) >= self::MAX_FILTERS) {
            Perf\Collector::cap('taint.filters');

            return $entry;
        }

        $facts = $this->entry_facts[$entry] ?? [];
        $position = self::getPosition($family, $depth);
        $fact = $facts[$position] ?? [null, []];
        $passed_keys = $fact[1];
        $passed_keys[$fetched_key] = true;

        // Only the class of none passes fetches of two different keys (see classPassesFetch()), and it passes any:
        // the filter knows it. Else the filters would be told apart by every set of keys fetched there: a call
        // made in a filter is copied into a filter of its context for each key fetched in its walk (see
        // passesFetch()), and its copy, which still observes the same open assignment, into a filter of that one
        // for each other key (e.g. a function-like whose walk reaches a call of itself passing it its parameter).
        if ($fact[0] === self::EXACT_KEY_CLASS && str_starts_with($fetched_key, '!')) {
            // the replacement of the value under a key passes the calls of all the other ones, still told apart by
            // the key fetched past it
            $facts[$position] = [self::EXACT_KEY_CLASS, $passed_keys];
        } elseif ($fact[0] === self::EXACT_KEY_CLASS) {
            // the calls of the class of that key, the only one passing it, or of keys with that start (a fetch of
            // the keys passes none)
            $facts[$position] = [':' . $fetched_key, []];
        } else {
            // (a fetch of the values passes most classes)
            $fetched = 0;
            $overwritten = 0;

            foreach ($passed_keys as $passed_key => $_) {
                if (str_starts_with($passed_key, '!')) {
                    $overwritten++;
                } elseif ($passed_key !== self::VALUES_KEY) {
                    $fetched++;
                }
            }

            // The replacement of the value under a key passes the calls of any other key: with a fetch past it, they
            // share no filter with those past two of them, whose taints the fetch would take.
            $facts[$position] = $fetched > 1 || $overwritten > 1 ? ['', []] : [$fact[0], $passed_keys];
        }

        $filter = $this->addEntry(
            $this->entry_nodes[$entry],
            $this->entry_kinds[$entry],
            $facts,
            $this->entry_bases[$entry],
            $this->entry_conditions[$entry] ?? [],
        );
        $this->entry_filters[$entry][$filter_key] = [$filter, $family, $depth, $fetched_key];

        foreach ($this->getCallerStates($entry) as $caller) {
            if ($this->passesFetch($caller, $family, $depth, $fetched_key, self::CONVERGENCE_LEVELS) === true) {
                $this->addEntryCaller($filter, $caller, $this->getSpecializationKey($entry, $caller));
            }
        }

        foreach ($this->getEntryCopies($entry) as $copy => $specialization_key) {
            $this->addFilterCopy($filter, $family, $depth, $fetched_key, $copy, $specialization_key);
        }

        return $filter;
    }

    /**
     * The copies (see copyToFilter()) of the calls entering $entry, which enter it as copies (see addEntryCaller()):
     * state => the specialization key of the call. A copy goes through the filters a call it copies enters, but
     * those for the positions it was copied for, whose fetches it tells apart itself.
     *
     * @return array<int, ?string>
     * @psalm-mutation-free
     */
    private function getEntryCopies(int $entry): array
    {
        $copies = [];
        $pending = [];

        foreach ($this->getCallerStates($entry) as $caller) {
            if (isset($this->state_copies[$caller])) {
                $pending[] = [$caller, $this->getSpecializationKey($entry, $caller)];
            }
        }

        while ($pending) {
            [$state, $specialization_key] = array_pop($pending);

            foreach ($this->state_copies[$state] as $copy => $_) {
                if (isset($this->copy_positions[$copy]) && !array_key_exists($copy, $copies)) {
                    $copies[$copy] = $specialization_key;

                    if (isset($this->state_copies[$copy])) {
                        $pending[] = [$copy, $specialization_key];
                    }
                }
            }
        }

        return $copies;
    }

    /**
     * Makes the copy of a call $copy (see copyToFilter()) one entering the filter $filter for the calls whose open
     * assignment of type $family at depth $depth a fetch of key $fetched_key doesn't ignore (see getFilter()), if
     * it doesn't ignore it: as a call if that's one of the calls entering its context at a position it was copied
     * for, which decides; else, as a copy if that's known without the calls entering its context, the call it
     * copies telling them apart by it otherwise.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addFilterCopy(
        int $filter,
        int $family,
        int $depth,
        string $fetched_key,
        int $copy,
        ?string $specialization_key,
    ): void {
        $is_copied_for = $this->isCopiedFor($copy, $family, $depth, $fetched_key);

        if ($this->passesFetch($copy, $family, $depth, $fetched_key, self::CONVERGENCE_LEVELS, $is_copied_for)
            === true
        ) {
            $this->addEntryCaller($filter, $copy, $specialization_key, !$is_copied_for);
        }
    }

    /**
     * Whether the copy of a call $copy (see copyToFilter()) tells apart the calls entering its context by whether a
     * fetch of key $fetched_key, or by the class (if null), of its open assignment of type $family at depth $depth:
     * that's one of those of the calls at a position it was copied for, and its context knows the class there, or
     * that the calls don't ignore that key, or nothing yet but that they know the class only per key (see
     * DEFERRED_CLASS). Else the call it copies tells them apart: telling them apart further for another key, after
     * the one the copy was made for, would make a filter for every set of keys fetched there.
     *
     * @psalm-mutation-free
     */
    private function isCopiedFor(int $copy, int $family, int $depth, ?string $fetched_key): bool
    {
        [$made, $closed] = $this->open_assignments[$this->state_keys[$copy] & 0xFFFFFFFF];
        $assignment = self::findOpenAssignment($made[$family], $closed[$family], $depth);

        if ($assignment === null) {
            // It doesn't know it anymore (see reach()), but the call it copies may, and leave it to its copies then: it
            // enters the filters as a call that any fetch passes.
            return true;
        }

        if ($assignment >= 0) {
            return false;
        }

        $position = self::getPosition($family, -$assignment);

        if ((($this->copy_positions[$copy] ?? 0) & self::getPositionBit($position)) === 0) {
            return false;
        }

        [$class, $passed_keys] = $this->entry_facts[($this->state_keys[$copy] >> 32) - 1][$position] ?? [null, []];

        if ($fetched_key === null || self::classDecidesFetch($class, $fetched_key)) {
            return $class !== null;
        }

        return isset($passed_keys[$fetched_key]) || (self::isDeferredClass($class) && $passed_keys === []);
    }

    /**
     * The filter of $entry for the calls meeting a condition, made if needed (see getFilter()), for a flow of a walk of
     * $entry that made no open assignment and closed $closed of those of the call of each expression type: that the
     * flow is anywhere in an array of them (see isAnywhereInArray()), or isn't if $anywhere is false, or that a
     * conversion of an array (see getNextOpenAssignments()) doesn't drop it if $anywhere is null.
     *
     * The flow has the same open assignments past the condition: it can come to it again, as in a loop. The calls of a
     * filter knowing it all meet it, or none of them does: null then.
     *
     * @param array{int, int} $closed
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getConditionFilter(int $entry, array $closed, ?bool $anywhere): ?int
    {
        $condition = ($anywhere === null ? 'conversion ' : 'anywhere ') . implode(' ', $closed);
        $conditions = $this->entry_conditions[$entry] ?? [];
        $met = $anywhere ?? true;

        if (isset($conditions[$condition])) {
            return $conditions[$condition] === $met ? $entry : null;
        }

        $filter_key = $condition . ($met ? '' : ' not');

        if (isset($this->entry_condition_filters[$entry][$filter_key])) {
            return $this->entry_condition_filters[$entry][$filter_key][0];
        }

        if (($this->entry_filter_counts[$this->entry_bases[$entry]] ?? 0) >= self::MAX_FILTERS) {
            Perf\Collector::cap('taint.filters');

            return $entry;
        }

        $conditions[$condition] = $met;
        $filter = $this->addEntry(
            $this->entry_nodes[$entry],
            $this->entry_kinds[$entry],
            $this->entry_facts[$entry] ?? [],
            $this->entry_bases[$entry],
            $conditions,
        );
        $this->entry_condition_filters[$entry][$filter_key] = [$filter, $closed, $anywhere];

        foreach ($this->getCallerStates($entry) as $caller) {
            if ($this->meetsCondition($caller, $closed, $anywhere)) {
                $this->addEntryCaller($filter, $caller, $this->getSpecializationKey($entry, $caller));
            }
        }

        return $filter;
    }

    /**
     * Whether the flows of state $state meet a condition of getConditionFilter()
     *
     * @param array{int, int} $closed
     * @psalm-mutation-free
     */
    private function meetsCondition(int $state, array $closed, ?bool $anywhere): bool
    {
        return $anywhere === null
            ? $this->passesConversion($state, $closed)
            : $this->passesAnywhere($state, $closed) === $anywhere;
    }

    /**
     * Whether a conversion of an array doesn't drop the flows of state $state entering a walk whose flow made
     * no open assignment and closed $closed of theirs of each expression type: unless the innermost open
     * assignment left is one of an array they made past any of a property they made. Those of the call
     * entering their own context are all outer ones, and how the two expression types interleave there isn't
     * known, so a conversion of an array of theirs doesn't drop them either. One of the call they put back under
     * its key (see applyPathType()) is one of an array they made, though. A value encoded in a string isn't
     * in an array, and a flow anywhere in an array is all of one (see getNextOpenAssignments()).
     *
     * @param array{int, int} $closed
     * @psalm-mutation-free
     */
    private function passesConversion(int $state, array $closed): bool
    {
        [$made] = $this->open_assignments[$this->state_keys[$state] & 0xFFFFFFFF];
        $array_assignments = $made[self::ARRAY_FAMILY];
        $array_left = count($array_assignments) - $closed[self::ARRAY_FAMILY];

        if ($array_left <= 0 || count($made[self::PROPERTY_FAMILY]) > $closed[self::PROPERTY_FAMILY]) {
            return true;
        }

        $innermost = $array_assignments[$array_left - 1];

        return $innermost >= 0
            && (isset($this->overwrite_path_types[$innermost])
                || $this->path_types[$innermost] === DataFlowGraph::SERIALIZATION_PATH_TYPE);
    }

    /**
     * Whether the flows of state $state entering a walk whose flow made no open assignment and closed $closed of
     * theirs of each expression type are anywhere in an array there (see isAnywhereInArray()): what is left of
     * their open assignments is none or overwrites. Only those outside of any context know it.
     *
     * @param array{int, int} $closed
     * @psalm-mutation-free
     */
    private function passesAnywhere(int $state, array $closed): bool
    {
        [$made, $state_closed] = $this->open_assignments[$this->state_keys[$state] & 0xFFFFFFFF];

        if ($state_closed[self::ARRAY_FAMILY] !== self::NO_CALL
            || count($made[self::PROPERTY_FAMILY]) > $closed[self::PROPERTY_FAMILY]
        ) {
            return false;
        }

        $array_assignments = $made[self::ARRAY_FAMILY];
        $array_left = count($array_assignments) - $closed[self::ARRAY_FAMILY];

        return $array_left <= 0 || isset($this->overwrite_path_types[$array_assignments[$array_left - 1]]);
    }

    /**
     * Whether a fetch of key $fetched_key doesn't ignore the open assignment of type $family at depth $depth
     * of the flows of state $state, or null if they don't know it: it is one of those of the flows entering
     * their context, which decides (see dependOnClass(), or getFilter() in a filter not split by class),
     * through $levels more convergences at most (see getAssignmentClass()).
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function passesFetch(
        int $state,
        int $family,
        int $depth,
        string $fetched_key,
        int $levels,
        bool $defer = true,
    ): ?bool {
        [$made, $closed] = $this->open_assignments[$this->state_keys[$state] & 0xFFFFFFFF];
        $assignment = self::findOpenAssignment($made[$family], $closed[$family], $depth);

        if ($assignment === null) {
            return true;
        }

        if ($assignment >= 0) {
            return self::classPassesFetch($this->getClass($assignment, $family), $fetched_key);
        }

        $context = ($this->state_keys[$state] >> 32) - 1;

        $is_convergence = $this->entry_kinds[$context] !== self::ENTRY_CALL;

        if ($is_convergence && $levels === 0) {
            Perf\Collector::cap('taint.convergence_levels');

            // see getAssignmentClass()
            return true;
        }

        $position = self::getPosition($family, -$assignment);
        $fact = $this->entry_facts[$context][$position] ?? null;
        $passes = self::factPassesFetch($fact, $fetched_key);

        if ($passes !== null || !$defer) {
            return $passes;
        }

        if (!$this->tracksClasses($context) || ($fact !== null && self::isDeferredClass($fact[0]))) {
            // (the calls of a convergence with the class of a key know it: asking them per key goes no further)
            if (!$is_convergence || ($fact !== null && $fact[0] === self::EXACT_KEY_CLASS)) {
                // A fetch in the walk of a call made there only asks whether it ignores that open assignment: the
                // flows go on in the filter of their context for the calls whose open assignment it doesn't ignore
                // (see getFilter()), one per fetched key and not per class. Else a call made past two observed
                // open assignments would take everything assigned under any key (e.g. the values of an array as
                // its keys).
                $filter = $this->getFilter($context, $family, -$assignment, $fetched_key);

                if ($filter === $context) {
                    // past MAX_FILTERS, the fetch doesn't ignore it
                    return true;
                }

                $this->copyToFilter($state, $filter, $position);

                return null;
            }

            // see getAssignmentClass()
            return true;
        }

        $this->dependOnClass($context, $position, $state, $is_convergence ? $levels - 1 : $levels);

        return null;
    }

    /**
     * The class (see getClass()) of the open assignment of type $family at depth $depth of the flows of state
     * $state, or null if they don't know it: it is one of those of the flows entering their context, which
     * decides (see dependOnClass()), through $levels more convergences at most.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getAssignmentClass(int $state, int $family, int $depth, int $levels, bool $defer = true): ?string
    {
        [$made, $closed] = $this->open_assignments[$this->state_keys[$state] & 0xFFFFFFFF];
        $assignment = self::findOpenAssignment($made[$family], $closed[$family], $depth);

        if ($assignment === null) {
            // no fetch ignores it
            return '';
        }

        if ($assignment >= 0) {
            return $this->getClass($assignment, $family);
        }

        $context = ($this->state_keys[$state] >> 32) - 1;

        $is_convergence = $this->entry_kinds[$context] !== self::ENTRY_CALL;

        if ($is_convergence && $levels === 0) {
            Perf\Collector::cap('taint.convergence_levels');

            // Made before the flows entering a convergence reached the convergence they are in themselves, and
            // so on through CONVERGENCE_LEVELS convergences. Telling apart the flows entering each of them by
            // the class of their open assignment there, in filters of it, would multiply the walks for every
            // combination of classes of the convergences they went through. So no fetch ignores it there: past
            // one, a flow may take taints it doesn't have, but takes all those it has.
            return '';
        }

        $position = self::getPosition($family, -$assignment);
        $class = $this->entry_facts[$context][$position][0] ?? null;

        if ($class !== null) {
            return $class;
        }

        if (!$this->tracksClasses($context)) {
            // Already in a filter, for the calls agreeing on other open assignments: a filter of it for each
            // class there too would make one for every combination of classes of the open assignments a walk
            // observes. So the calls entering it only know it per fetched key: the flows of a walk of the call
            // depending on it go on in a filter of that walk for the calls with a deferred class there, whose
            // fetches observing it ask them per key too (see passesFetch()). In a convergence, no fetch ignores
            // it, as above.
            return $is_convergence ? '' : self::DEFERRED_CLASS;
        }

        if ($defer) {
            $this->dependOnClass($context, $position, $state, $is_convergence ? $levels - 1 : $levels);
        }

        return null;
    }

    /**
     * The class of an open assignment of type $family: what decides whether a fetch ignores it (see
     * shouldIgnoreFetch()). That's its key, prefixed with ':' (see DataFlowGraph::keysMayBeEqual()), KEY_CLASS
     * for an array key, UNKEYED_VALUE_CLASS for an array value under a key not known, SERIALIZATION_CLASS for a
     * value encoded in a string, or '' if no fetch ignores it.
     *
     * @psalm-mutation-free
     */
    private function getClass(int $assignment, int $family): string
    {
        $assignment_type = $this->path_types[$assignment];
        $expression_type = self::FAMILIES[$family];

        if ($assignment_type === 'arraykey-assignment') {
            return self::KEY_CLASS;
        }

        if ($assignment_type === DataFlowGraph::SERIALIZATION_PATH_TYPE) {
            return self::SERIALIZATION_CLASS;
        }

        if ($family === self::ARRAY_FAMILY && $assignment_type === 'arrayvalue-assignment') {
            return self::UNKEYED_VALUE_CLASS;
        }

        return $assignment_type !== $expression_type . '-assignment'
            && str_starts_with($assignment_type, $expression_type . '-assignment-')
            ? ':' . substr($assignment_type, strlen($expression_type) + 12)
            : '';
    }

    /**
     * The position of the open assignment of type $family at depth $depth (counting from the innermost)
     *
     * @psalm-pure
     */
    private static function getPosition(int $family, int $depth): int
    {
        return ($family << self::DEPTH_BITS) | $depth;
    }

    /**
     * The bit of position $position (of an open assignment of the calls entering a context, see getPosition()) in a
     * bit set of positions: the depth of one of those is MAX_CALL_OPEN_ASSIGNMENT_DEPTH at most
     *
     * @psalm-pure
     */
    private static function getPositionBit(int $position): int
    {
        return 1 << (($position >> self::DEPTH_BITS) * (self::MAX_CALL_OPEN_ASSIGNMENT_DEPTH + 1)
            + ($position & self::DEPTH_MASK));
    }

    /**
     * Whether the calls with class $class (see getAssignmentClass()) are told apart per fetched key: by the calls
     * entering their context (DEFERRED_CLASS), or by their key (EXACT_KEY_CLASS)
     *
     * @psalm-pure
     */
    private static function isDeferredClass(?string $class): bool
    {
        return $class === self::DEFERRED_CLASS || $class === self::EXACT_KEY_CLASS;
    }

    /**
     * Whether class $class (see getClass()) of an open assignment decides whether a fetch of key $fetched_key ignores
     * it, without asking the calls entering the context: the class of a key known exactly does for a fetch of the
     * values, which takes what was assigned under any key (see VALUES_KEY).
     *
     * @psalm-pure
     */
    private static function classDecidesFetch(?string $class, string $fetched_key): bool
    {
        return $class !== null
            && (!self::isDeferredClass($class)
                || ($class === self::EXACT_KEY_CLASS && $fetched_key === self::VALUES_KEY));
    }

    /**
     * Whether a fetch of key $fetched_key doesn't ignore the open assignment of the calls entering a context that it
     * knows $fact of (see $entry_facts), or null if only those calls know
     *
     * @param array{?string, array<string, true>}|null $fact
     * @psalm-pure
     */
    private static function factPassesFetch(?array $fact, string $fetched_key): ?bool
    {
        if ($fact === null) {
            return null;
        }

        [$class, $passed_keys] = $fact;

        if (self::classDecidesFetch($class, $fetched_key)) {
            return self::classPassesFetch((string) $class, $fetched_key);
        }

        if (isset($passed_keys[$fetched_key])) {
            return true;
        }

        // a fetch of the keys takes nothing assigned under a key (see classPassesFetch())
        return $class === self::EXACT_KEY_CLASS && $fetched_key === '' ? false : null;
    }

    /**
     * @psalm-pure
     */
    private static function classPassesFetch(string $class, string $fetched_key): bool
    {
        if (str_starts_with($fetched_key, '!')) {
            // the replacement of the value under a key (see getPathTypeEffects()): only what was assigned under
            // that key goes
            return $class !== ':' . substr($fetched_key, 1);
        }

        if ($fetched_key === self::VALUES_KEY) {
            return $class !== self::KEY_CLASS;
        }

        if ($class === self::KEY_CLASS) {
            // only a fetch of the key takes what was assigned to it
            return $fetched_key === '';
        }

        if ($class === self::UNKEYED_VALUE_CLASS) {
            // a value assigned under any key: the keys of the array don't hold it
            return $fetched_key !== '';
        }

        if ($class === '' || $class === self::SERIALIZATION_CLASS) {
            return true;
        }

        return DataFlowGraph::fetchMayTake(substr($class, 1), $fetched_key);
    }

    /**
     * What the flows of state $state, in the walk of $entry, do depends on the class of the open assignment
     * at position $position of the calls entering $entry. They go on in each filter of $entry for the calls
     * with a given class there (see dependOnClass()), as they would in $entry, but knowing it. The calls
     * that don't know it either find it through $levels more convergences at most (see getAssignmentClass()).
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function dependOnClass(int $entry, int $position, int $state, int $levels): void
    {
        $this->entry_class_dependents[$entry][$position][$state] = true;

        if (isset($this->entry_class_filters[$entry][$position])) {
            // again if the state got more taints since
            foreach ($this->entry_class_filters[$entry][$position] as $filter) {
                $this->copyToFilter($state, $filter, $position);
            }

            return;
        }

        $this->entry_class_filters[$entry][$position] = [];
        $this->entry_class_levels[$entry][$position] = $levels;

        foreach ($this->getCallerStates($entry) as $caller) {
            $this->addClassFilterCaller($entry, $position, $caller, $this->getSpecializationKey($entry, $caller));
        }

        foreach ($this->getEntryCopies($entry) as $copy => $specialization_key) {
            $this->addClassFilterCaller($entry, $position, $copy, $specialization_key, true);
        }
    }

    /**
     * Makes the call of state $caller one entering the filter of $entry for the calls with its class of open
     * assignment at position $position, unless it doesn't know it yet (see getAssignmentClass()).
     *
     * A filter for the calls of a given class knows it, and its walk goes on from the states of the walk of
     * $entry that depend on it (see dependOnClass()), like the walk of $entry for those calls.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addClassFilterCaller(
        int $entry,
        int $position,
        int $caller,
        ?string $specialization_key,
        bool $as_copy = false,
    ): void {
        if ($as_copy) {
            // the walk of the filter of its class only differs for it at a position it was copied for (see
            // addEntryCaller())
            $as_copy = !$this->isCopiedFor($caller, $position >> self::DEPTH_BITS, $position & self::DEPTH_MASK, null);
        }

        $class = $this->getAssignmentClass(
            $caller,
            $position >> self::DEPTH_BITS,
            $position & self::DEPTH_MASK,
            $this->entry_class_levels[$entry][$position],
            !$as_copy,
        );

        if ($class === null) {
            return;
        }

        if (str_starts_with($class, ':') && DataFlowGraph::isKnownExactly(substr($class, 1))) {
            // (the class of a key not known exactly, as one whose start only is known, passes fetches of other keys
            // too: it gets its own)
            $class = self::EXACT_KEY_CLASS;
        } elseif ($class === self::DEFERRED_CLASS && $this->entry_kinds[$entry] !== self::ENTRY_CALL) {
            // no fetch in the walk of a convergence asks per key (see passesFetch())
            $class = '';
        }

        if (!isset($this->entry_class_filters[$entry][$position][$class])
            && ($this->entry_filter_counts[$this->entry_bases[$entry]] ?? 0) >= self::MAX_FILTERS
        ) {
            Perf\Collector::cap('taint.filters');

            // past MAX_FILTERS, the calls of a class with no filter yet go on in the filter of the class of none,
            // which every fetch takes (see tracksClasses()): one walk for each class of the arrays a function is
            // called with made most of the states on large code bases
            $class = '';
        }

        if (!isset($this->entry_class_filters[$entry][$position][$class])) {
            $facts = $this->entry_facts[$entry] ?? [];
            $facts[$position] = [$class, []];

            $filter = $this->addEntry(
                $this->entry_nodes[$entry],
                $this->entry_kinds[$entry],
                $facts,
                $this->entry_bases[$entry],
                $this->entry_conditions[$entry] ?? [],
            );
            $this->entry_class_filters[$entry][$position][$class] = $filter;

            foreach ($this->entry_class_dependents[$entry][$position] ?? [] as $state => $_) {
                $this->copyToFilter($state, $filter, $position);
            }
        }

        $this->addEntryCaller(
            $this->entry_class_filters[$entry][$position][$class],
            $caller,
            $specialization_key,
            $as_copy,
        );
    }

    /**
     * Copies state $state into filter $filter of its context. For a call whose walk depends on the open assignment
     * at position $position of the calls entering that context, the copy only enters the filters of the walk of
     * the call that depend on it (see addEntryCaller()): the rest of the walk is the same for the calls of the
     * filter as for the others, and the state itself goes on through it. It is widened like any flow past
     * WIDENING_STATES at its node (see reach()): it then loses what the state knows of those calls, which bounds
     * the states the copies of many filters make at a node.
     *
     * @psalm-external-mutation-free
     */
    private function copyToFilter(int $state, int $filter, int $position): void
    {
        $this->copied_position = self::getPositionBit($position);
        $this->reach(
            $this->state_nodes[$state],
            $filter,
            $this->state_keys[$state] & 0xFFFFFFFF,
            $this->state_kept[$state],
            $this->state_added[$state],
            $state,
            -1,
        );
        $this->copied_position = 0;
    }

    /**
     * The body walk of $entry reached $exit_id, an exit of the function-like entered: an unspecialized node whose
     * specializations lead back to call sites (see walk()), from state $state. Continues it at the call site of each
     * call entering $entry (see exitThroughCaller()).
     *
     * @psalm-external-mutation-free
     */
    private function addEntryExit(
        int $entry,
        string $exit_id,
        int $open_assignments,
        int $state,
        int $kept,
        int $added,
    ): void {
        $exit_key = $exit_id . ' ' . $open_assignments;
        $exit = $this->entry_exits[$entry][$exit_key] ?? [$exit_id, $open_assignments, 0, 0, []];
        $new_kept = $kept & ~$exit[2];
        $new_added = $added & ~$exit[3];

        if ($new_kept === 0 && $new_added === 0 && $exit[4]) {
            return;
        }

        $reaches = $exit[4];
        $reaches[] = [$state, $new_kept, $new_added];
        $this->entry_exits[$entry][$exit_key] = [
            $exit_id,
            $open_assignments,
            $exit[2] | $new_kept,
            $exit[3] | $new_added,
            $reaches,
        ];

        foreach ($this->getCallerStates($entry) as $caller) {
            $this->exitThroughCaller(
                $entry,
                $exit_id,
                $open_assignments,
                $state,
                $new_kept,
                $new_added,
                $caller,
                $this->getSpecializationKey($entry, $caller),
            );
        }
    }

    /**
     * Continues an exit of the function-like entered, reached by the body walk of $entry, in the context of one call
     * entering it: at that call's specialization of the exit node if it has one. Else the call site doesn't use it,
     * and the flow ends: its specialization of the exit, if any, was left out with the others that have no
     * outgoing edge (see TaintFlowGraph::connectSinksAndSources()). The walk leaves the calls at the exits of other
     * function-likes and at shared state instead (see leaveCalls()).
     *
     * @psalm-external-mutation-free
     */
    private function exitThroughCaller(
        int $entry,
        string $exit_id,
        int $open_assignments,
        int $state,
        int $kept,
        int $added,
        int $caller,
        ?string $specialization_key,
    ): void {
        if ($specialization_key === null || !isset($this->specializations[$exit_id][$specialization_key])) {
            return;
        }

        $this->reach(
            $this->specializations[$exit_id][$specialization_key],
            ($this->state_keys[$caller] >> 32) - 1,
            $this->composeOpenAssignments($this->state_keys[$caller] & 0xFFFFFFFF, $open_assignments),
            $this->getPassedTaints($entry, $this->state_kept[$caller]) & $kept,
            ($this->getPassedTaints($entry, $this->state_added[$caller]) & $kept)
                | $this->getTaintsAddedTo($this->state_kept[$caller] | $this->state_added[$caller], $added),
            $state,
            -1,
            $caller,
        );
    }

    /**
     * What a walk adding $added adds to flows with the taints $taints: only what isn't user input if they have none
     * that a path adds user input to (see walkEdges()), which the walk doesn't know
     *
     * @psalm-mutation-free
     */
    private function getTaintsAddedTo(int $taints, int $added): int
    {
        $input_taints = $this->input_taints_and_shadows;

        // a walk decoding hexadecimal digits adds ENCODED_INPUT with what they decode to
        if (($taints & $added & TaintKind::ENCODED_INPUT) !== 0) {
            return $added;
        }

        if (($taints & $input_taints & ~TaintKind::NUMERIC_ONLY) !== 0) {
            return $added;
        }

        // a number the walk converted what it decoded to doesn't hold ENCODED_INPUT anymore
        return $added & ~(($taints & TaintKind::ENCODED_INPUT) !== 0
            ? $input_taints & ~TaintKind::NUMERIC_ONLY
            : $input_taints | TaintKind::ENCODED_INPUT);
    }

    /**
     * The specialized nodes isExitOfEntered() accepts for $entered_id, found in one pass over the graph
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    private function getExitsOfEntered(string $entered_id): array
    {
        $prefix = $entered_id . TaintFlowGraph::SPECIALIZATION_SEPARATOR;
        $calls = [];

        foreach ((array) ($this->specialization_links[$entered_id] ?? []) as $specialized_id) {
            if (str_starts_with($specialized_id, $prefix)) {
                $calls[substr($specialized_id, strlen($prefix))] = true;
            }
        }

        $exits = [];

        foreach ($this->specializations as $id => $specializations) {
            foreach ($specializations as $specialization_key => $_) {
                if (isset($this->nodes[$prefix . $specialization_key])) {
                    $exits[$id] = true;

                    break;
                }
            }
        }

        foreach ($calls === [] ? [] : $this->nodes as $id => $_) {
            $separator = strpos($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR);

            if ($separator !== false
                && isset($calls[substr($id, $separator + strlen(TaintFlowGraph::SPECIALIZATION_SEPARATOR))])
                && isset($this->specializations[substr($id, 0, $separator)])
            ) {
                $exits[substr($id, 0, $separator)] = true;
            }
        }

        return $exits;
    }

    /**
     * Whether exit $exit_id is one of the function-like of the unspecialized node $entered_id a specialized call
     * entered: that one is specialized for some of the calls the exit is (whether or not a given call uses the
     * exit, that is whether it has a specialization of it: see TaintFlowGraph::connectSinksAndSources()).
     *
     * @psalm-external-mutation-free
     */
    private function isExitOfEntered(string $exit_id, string $entered_id): bool
    {
        if (!isset($this->exits_of_entered[$entered_id][$exit_id])) {
            $is_exit = false;

            foreach ($this->specializations[$exit_id] ?? [] as $specialization_key => $_) {
                if (isset($this->nodes[$entered_id . TaintFlowGraph::SPECIALIZATION_SEPARATOR . $specialization_key])) {
                    $is_exit = true;

                    break;
                }
            }

            // or for a call that doesn't use it: its specialization of the exit has no outgoing edge
            $prefix = $entered_id . TaintFlowGraph::SPECIALIZATION_SEPARATOR;

            foreach ($is_exit ? [] : (array) ($this->specialization_links[$entered_id] ?? []) as $specialized_id) {
                if (str_starts_with($specialized_id, $prefix)
                    && isset($this->nodes[
                        $exit_id . TaintFlowGraph::SPECIALIZATION_SEPARATOR . substr($specialized_id, strlen($prefix))
                    ])
                ) {
                    $is_exit = true;

                    break;
                }
            }

            $this->exits_of_entered[$entered_id][$exit_id] = $is_exit;
        }

        return $this->exits_of_entered[$entered_id][$exit_id];
    }

    /**
     * The walk of $entry reached sink $sink_id from node $predecessor_id in state $state (seen through the calls of
     * $link, see buildTrace()). That flow depends on the calls entering $entry. For a specialized call, it is a
     * finding for every one of them (see addSinkThroughCaller()). For a convergence, it reports the taints of the flows
     * entering it that it keeps, and those it adds, and is recorded to report those that the flows entering it later
     * have (see addEntryTaints()).
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addSink(
        int $entry,
        string $sink_id,
        string $predecessor_id,
        int $state,
        int $link,
        int $kept,
        int $added,
    ): void {
        $sink_key = $sink_id . ' ' . $predecessor_id;
        $sink = $this->entry_sinks[$entry][$sink_key] ?? [$sink_id, 0, 0, []];
        $new_kept = $kept & ~$sink[1];
        $new_added = $added & ~$sink[2];

        if ($new_kept === 0 && $new_added === 0) {
            return;
        }

        $reaches = $sink[3];
        $reaches[] = [$state, $link, $new_kept, $new_added];
        $all_added = $sink[2] | $new_added;
        $this->entry_sinks[$entry][$sink_key] = [$sink_id, $sink[1] | $new_kept, $all_added, $reaches];

        if ($this->entry_kinds[$entry] !== self::ENTRY_CALL) {
            $entry_taints = $this->entry_taints[$entry] ?? 0;
            $taints = (($entry_taints & $new_kept) | $this->getTaintsAddedTo($entry_taints, $new_added))
                & $this->sink_taints[$sink_id];

            if ($taints !== 0) {
                $this->reportFlow($sink_id, $state, -1, $link, $taints);
            }

            return;
        }

        // A taint the walk also adds may have its source in the walk: that sink is replayed through every call. So are
        // the overlapping kinds, which reportFlow() drops by each other in a call: they stay in one with its others.
        $unshared_kept = $new_kept & (
            $all_added | $this->state_added[$state] | $this->sink_taints[$sink_id] & self::OVERLAPPING_TAINTS
        );
        $shared_kept = $new_kept & ~$unshared_kept;

        if (!isset($this->entry_sink_origins[$entry])) {
            $this->entry_sink_origins[$entry] = [];

            foreach ($this->getCallerStates($entry) as $caller) {
                $this->getSinkCallerTaints($entry, $caller);
            }
        }

        if ($unshared_kept !== 0 || $new_added !== 0) {
            $this->entry_unshared_sinks[$entry][$sink_key] = true;
        }

        // Breadth first: an entry records the sink with the calls of the first flow reaching it (see getLink()), and
        // depth first, those would be a path through most of the entries of functions calling each other.
        $this->sink_replays[] = [$entry, $sink_id, $state, $link, $shared_kept, $unshared_kept, $new_added];

        if (count($this->sink_replays) > 1) {
            return;
        }

        for ($i = 0; isset($this->sink_replays[$i]); $i++) {
            [$entry, $sink_id, $state, $link, $shared_kept, $unshared_kept, $new_added] = $this->sink_replays[$i];

            // in the order of the calls, as the first to report a finding decides its trace
            foreach ($this->getCallerStates($entry) as $caller) {
                $taints = $shared_kept === 0
                    ? 0
                    : ($this->state_keys[$caller] >> 32 === 0
                        && ($this->state_added[$caller]
                            & ~($this->entry_sink_caller_taints[$entry][$caller] ?? 0)) !== 0
                        ? $this->getSinkCallerTaints($entry, $caller)
                        : $this->entry_sink_callers[$entry][$caller] ?? 0);
                $caller_kept = ($shared_kept & $taints) | $unshared_kept;

                if ($caller_kept !== 0 || $new_added !== 0) {
                    $this->addSinkThroughCaller($entry, $sink_id, $state, $link, $caller_kept, $new_added, $caller);
                }
            }
        }

        $this->sink_replays = [];
    }

    /**
     * The taints for which call $caller of $entry stands for the others when the sinks of the entry are replayed
     * (see addSink()). reportFlow() identifies a finding by sink, predecessor, source and taint: of the calls
     * outside any context with the same source for a taint, only the first of them reports it, so only that one is
     * replayed for it. A call inside a context, and a taint whose source isn't certain (see buildTrace()) or that
     * reportFlow() drops by another (see OVERLAPPING_TAINTS), are replayed as they are.
     *
     * @psalm-external-mutation-free
     */
    private function getSinkCallerTaints(int $entry, int $caller): int
    {
        if ($this->state_keys[$caller] >> 32 !== 0) {
            $this->entry_sink_callers[$entry][$caller] = self::ALL_TAINTS;

            return self::ALL_TAINTS;
        }

        if (!isset($this->entry_sink_ranks[$entry][$caller])) {
            $this->entry_sink_ranks[$entry][$caller] = count($this->entry_sink_ranks[$entry] ?? []);
        }

        // a sink takes no shadow (see TaintShadows)
        $taints = $this->getPassedTaints($entry, $this->state_added[$caller])
            & ~TaintShadows::INTERNAL
            & ~$this->getPassedTaints($entry, $this->entry_sink_caller_taints[$entry][$caller] ?? 0);
        $this->entry_sink_caller_taints[$entry][$caller] = $this->state_added[$caller];

        for ($taint = 1; $taints !== 0; $taint <<= 1) {
            if (($taints & $taint) === 0) {
                continue;
            }

            $taints &= ~$taint;
            $trace = $this->buildTrace($caller, 0, $this->getPassedFrom($entry, $taint), true);
            $origin = $trace[0][0] ?? null;

            // without a certain source, the call stands for itself
            if ($origin !== null && isset($this->sources[$origin])) {
                $first = $this->entry_sink_origins[$entry][$origin][$taint] ?? null;

                if ($first !== null) {
                    if ($this->entry_sink_ranks[$entry][$caller] > $this->entry_sink_ranks[$entry][$first]) {
                        continue;
                    }

                    // a call before it gets the taint later: it reports the sinks reached from now on
                    $this->entry_sink_callers[$entry][$first] &= ~$taint;
                }

                $this->entry_sink_origins[$entry][$origin][$taint] = $caller;
            }

            $this->entry_sink_callers[$entry][$caller] = ($this->entry_sink_callers[$entry][$caller] ?? 0) | $taint;
        }

        return $this->entry_sink_callers[$entry][$caller] ?? 0;
    }

    /**
     * The taints of the flows of state $state, whatever call entered their context: its taints are those of
     * all the flows entering it (see addEntryTaints())
     *
     * @psalm-mutation-free
     */
    private function getUnionTaints(int $state): int
    {
        $context = ($this->state_keys[$state] >> 32) - 1;

        if ($context === -1) {
            return $this->state_added[$state];
        }

        $taints = $this->entry_taints[$context] ?? 0;

        return ($taints & $this->state_kept[$state]) | $this->getTaintsAddedTo($taints, $this->state_added[$state]);
    }

    /**
     * The flows of state $caller entering $entry have its taints (see getUnionTaints()): if it is a
     * convergence, reports those that the sinks its walk reached keep (see addSink()). So do
     * the flows of its walk entering other entries.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addEntryTaints(int $entry, int $caller): void
    {
        $passed_taints = $this->getPassedTaints($entry, $this->getUnionTaints($caller));
        $new_taints = $passed_taints & ~($this->entry_taints[$entry] ?? 0);
        $specialization_key = $this->getSpecializationKey($entry, $caller);
        $new_site_taints = 0;
        $caller_context = -1;
        $new_context = false;

        // the flows of the walk of an impure function-like go on in the context of each call (see leaveCalls())
        if (isset($this->impure_entries[$this->entry_bases[$entry]])) {
            $caller_context = $this->getLeavingContext((($this->state_keys[$caller] >> 32) - 1));
            $new_context = !isset($this->entry_caller_contexts[$entry][$caller_context]);

            if ($new_context) {
                $this->entry_caller_contexts[$entry][$caller_context] = $caller_context === -1 ? -1 : $caller;
            }
        }

        if ($specialization_key !== null) {
            $site_taints = $this->entry_site_taints[$entry][$specialization_key] ?? 0;
            $new_site_taints = $passed_taints & ~$site_taints;
            $this->entry_site_taints[$entry][$specialization_key] = $site_taints | $passed_taints;
        }

        if ($new_taints === 0 && isset($this->entry_taints[$entry])) {
            // the other call sites get them, if the flows left through the call sites (see reachCallSites()), and
            // the context of a new call those that went on in each context
            if ($new_site_taints !== 0 || $new_context) {
                foreach ($this->entry_leaving_states[$entry] ?? [] as $state => [$id, $open_assignments, $mode]) {
                    if ($mode === self::LEAVE_THROUGH_CALL_SITES && $new_site_taints !== 0) {
                        $this->reachCallSites($state, $id, $open_assignments);
                    } elseif ($mode === self::LEAVE_TO_CALLERS && $new_context) {
                        $this->reach(
                            $id,
                            $caller_context,
                            $open_assignments,
                            0,
                            $this->getUnionTaints($state),
                            $state,
                            -1,
                            $this->entry_caller_contexts[$entry][$caller_context],
                        );
                    }
                }
            }

            return;
        }

        $old_taints = $this->entry_taints[$entry] ?? 0;
        $this->entry_taints[$entry] = $old_taints | $new_taints;

        if ($new_taints !== 0) {
            $this->entry_taint_callers[$entry] .= pack('q3', $caller, $new_taints, $this->sequence++);
        }

        // the flows of its walk that left the calls entering it get the new taints too (see leaveCalls())
        foreach ($this->entry_leaving_states[$entry] ?? [] as $state => [$id, $open_assignments, $mode]) {
            $this->goOnFromLeft($state, $id, $open_assignments, $mode);
        }

        // the sinks of a specialized call entry are reported through each call (see addSink())
        $sinks = $this->entry_kinds[$entry] === self::ENTRY_CALL ? [] : $this->entry_sinks[$entry] ?? [];

        foreach ($sinks as [$sink_id, , , $reaches]) {
            foreach ($reaches as [$state, $link, $kept, $added]) {
                $new_added = $this->getTaintsAddedTo($old_taints | $new_taints, $added)
                    & ~$this->getTaintsAddedTo($old_taints, $added);
                $reported = (($new_taints & $kept) | $new_added) & $this->sink_taints[$sink_id];

                if ($reported !== 0) {
                    $this->reportFlow($sink_id, $state, -1, $link, $reported);
                }
            }
        }

        // so do the flows of its walk entering other convergences
        if ($this->entry_taint_dependents[$entry] !== '') {
            $dependents = unpack('V*', $this->entry_taint_dependents[$entry]);

            for ($i = 1, $count = count($dependents); $i < $count; $i += 2) {
                $this->addEntryTaints($dependents[$i + 1], $dependents[$i]);
            }
        }
    }

    /**
     * Reports a flow into a sink reached by the body walk of entry $entry, as seen from one call entering it. If
     * that call is itself made inside the body walk of an enclosing entry, the flow is a finding for every
     * call entering that one instead.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addSinkThroughCaller(
        int $entry,
        string $sink_id,
        int $state,
        int $link,
        int $kept,
        int $added,
        int $caller,
    ): void {
        $caller_kept = $this->getPassedTaints($entry, $this->state_kept[$caller]) & $kept;
        $caller_added = ($this->getPassedTaints($entry, $this->state_added[$caller]) & $kept)
            | $this->getTaintsAddedTo($this->state_kept[$caller] | $this->state_added[$caller], $added);
        $context = ($this->state_keys[$caller] >> 32) - 1;
        $sink_taints = $this->sink_taints[$sink_id];

        if ($context === -1) {
            if (($caller_added & $sink_taints) !== 0) {
                $this->reportFlow($sink_id, $state, $caller, $link, $caller_added & $sink_taints);
            }

            return;
        }

        if ((($caller_kept | $caller_added) & $sink_taints) === 0) {
            return;
        }

        $predecessor_id = $this->state_nodes[$state];

        $sink = $this->entry_sinks[$context][$sink_id . ' ' . $predecessor_id] ?? null;

        // the link is made only for a flow that gets recorded
        if ($sink !== null && ($caller_kept & ~$sink[1]) === 0 && ($caller_added & ~$sink[2]) === 0) {
            return;
        }

        $this->addSink(
            $context,
            $sink_id,
            $predecessor_id,
            $state,
            $this->getLink($caller, $link),
            $caller_kept,
            $caller_added,
        );
    }

    /**
     * The caller link (see buildTrace()) of the call of state $caller, enclosing those of $link
     *
     * @psalm-external-mutation-free
     */
    private function getLink(int $caller, int $link): int
    {
        $key = self::packKey($caller, $link, 32);

        if (!isset($this->link_ids[$key])) {
            $this->link_ids[$key] = count($this->links);
            $this->links[] = ($caller << 32) | $link;
        }

        return $this->link_ids[$key];
    }

    /**
     * Records the flows of taints $taints from state $state (seen through the call of state $caller if any,
     * and those of $link, see buildTrace()) into sink $sink_id, to report once the walk is done (see
     * reportFlows()), unless already looked at.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function reportFlow(string $sink_id, int $state, int $caller, int $link, int $taints): void
    {
        $pointer_key = $state . ' ' . $caller . ' ' . $link;
        $looked_at = $this->reported_pointers[$sink_id][$pointer_key] ?? 0;
        $taints &= ~$looked_at;

        if ($taints === 0) {
            return;
        }

        $this->reported_pointers[$sink_id][$pointer_key] = $looked_at | $taints;

        if ($caller !== -1) {
            $link = $this->getLink($caller, $link);
        }

        $this->flows[] = [$sink_id, $state, $link, $taints, $this->sequence];
    }

    /**
     * Reports the flows into sinks the walk reached (see reportFlow()), in the order it reached them, unless already
     * reported. Nothing the walk does depends on what is reported: deferred to the fixed point, the trace of each
     * flow is rebuilt from the graph as it was when the flow reached its sink (see buildTrace()), and the walks back
     * to the origins of the flows share what they found (see $trace_origins).
     *
     * A flow is identified by its origin and by the node it enters the sink from: the origin keeps distinct
     * sources apart where they share that node (e.g. two calls to a specialized function), the node keeps
     * distinct call sites of the same source apart. Each taint kind is reported once per flow, whichever
     * classes using a trait or inheriting a method it goes through the body of the trait or of the method for.
     *
     * @param array<int, int> $bounded the entries past MAX_FILTER_STATES, as keys
     */
    private function reportFlows(array $bounded): void
    {
        // in the order of their times, which the origins kept hold for from then on (see $trace_origins)
        foreach ($this->flows as [$sink_id, $state, $link, $taints, $time]) {
            $this->reportRecordedFlow($sink_id, $state, $link, $taints, $time);
        }

        $this->flows = [];

        foreach ($bounded as $entry => $_) {
            foreach ($this->getFlowsOfConvergedCalls($entry) as [$sink_id, $state, $link, $taint]) {
                $this->reportRecordedFlow($sink_id, $state, $link, $taint, $this->sequence);
            }
        }

        $this->trace_origins = [];
        $this->trace_origin_jumps = [];
        $this->trace_jump_sets = [0];
        $this->trace_origin_untils = [];
        $this->trace_frames = [];
        $this->call_stacks = [-1 << 32];
        $this->call_stack_ids = [];
        $this->call_stack_pushes = [];
        $this->chain_lasts = [];
        $this->chain_added = [];
    }

    /**
     * The flows of the calls entering $entry into the sinks reached past the convergences its flows entered only for
     * being past MAX_FILTER_STATES. A convergence reports, for each taint, the first flow giving it alone (see
     * getRootCaller()): these are those of the other calls, one for each origin, as if the flows had stayed in the walk
     * of the entry.
     *
     * @return iterable<array{string, int, int, int}> sink id, state the flow enters it from, caller link, taint
     * @psalm-external-mutation-free
     */
    private function getFlowsOfConvergedCalls(int $entry): iterable
    {
        // the walks of the entry whose calls have the same origins share a search
        $searches = [];
        $callers = [];
        $inner_calls = [];
        $known_givers = [];
        $contexts = array_keys($this->entry_bases, $entry, true);
        $sunk_taints = $this->getTaintsSunkByConvergences($contexts);

        if ($sunk_taints === 0) {
            return;
        }

        foreach ($contexts as $context) {
            $inner_calls[$context] = [];
            $callers[$context] = $this->getOriginsOfCalls(
                $context,
                $sunk_taints,
                $known_givers,
                $inner_calls[$context],
            );
            $taints_by_origin = [];

            foreach ($callers[$context] as $origin => $callers_by_taint) {
                $taints_by_origin[$origin] = 0;

                foreach ($callers_by_taint as $taint => $_) {
                    $taints_by_origin[$origin] |= $taint;
                }
            }

            ksort($taints_by_origin, SORT_STRING);
            $search = serialize($taints_by_origin);
            $searches[$search] ??= [$taints_by_origin, []];
            $searches[$search][1][] = $context;
        }

        foreach ($searches as [$taints_by_origin, $contexts]) {
            $givers = $this->getConvergencesOfCalls($contexts, $taints_by_origin);
            $looked_at = [];
            $reported_origins = [];

            foreach ($taints_by_origin as $origin => $_) {
                $reported_origins[$origin] = TaintFlowGraph::getReportedId($origin, $this->codebase);
            }

            foreach ($givers as $convergence => $givers_by_taint) {
                foreach ($this->entry_sinks[$convergence] ?? [] as [$sink_id, , , $reaches]) {
                    foreach ($reaches as [$state, $link, $kept, $added]) {
                        // a taint the walk adds has its origin there
                        $kept &= $this->sink_taints[$sink_id] & ~$added & ~$this->state_added[$state];
                        $flow_key = $sink_id . ' ' . $this->state_nodes[$state];

                        foreach ($givers_by_taint as $taint => $_) {
                            if (($kept & $taint) === 0 || (($looked_at[$flow_key] ?? 0) & $taint) !== 0) {
                                continue;
                            }

                            $looked_at[$flow_key] = ($looked_at[$flow_key] ?? 0) | $taint;
                            $reported = $this->reported_flows[$this->getSinkKey($sink_id)][
                                TaintFlowGraph::getReportedId($this->state_nodes[$state], $this->codebase)
                            ] ?? [];
                            $context = null;
                            $link_to_entry = $link;

                            foreach ($taints_by_origin as $origin => $taints) {
                                // most are reported already: the calls of the others are only looked for then
                                if ((($reported[$reported_origins[$origin]] ?? 0) & $taint) !== 0
                                    || ($this->getReportedTaints($sink_id, $taints & $kept) & $taint) === 0
                                ) {
                                    continue;
                                }

                                if ($context === null) {
                                    [$context, $link_to_entry] = $this->linkToEntry(
                                        $convergence,
                                        $taint,
                                        $link,
                                        $givers,
                                    );
                                }

                                [$caller, $entered] = $callers[$context][$origin][$taint];

                                yield [
                                    $sink_id,
                                    $state,
                                    $this->linkToOrigin(
                                        $context,
                                        $caller,
                                        $entered,
                                        $taint,
                                        $link_to_entry,
                                        $inner_calls[$context],
                                    ),
                                    $taint,
                                ];
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * The walk of an entry the flows of taint $taint came to $convergence from, through those of $givers (see
     * getConvergencesOfCalls()), and the caller link leading a trace back there from a sink reached through the calls
     * of $link: the state that gave each of those convergences the taint stands for a call entering it.
     *
     * @param array<int, array<int, int>> $givers
     * @return array{int, int}
     * @psalm-external-mutation-free
     */
    private function linkToEntry(int $convergence, int $taint, int $link, array $givers): array
    {
        $context = $convergence;

        while (isset($givers[$context])) {
            $giver = $givers[$context][$taint];
            $link = $this->getLink($giver, $link);
            $context = ($this->state_keys[$giver] >> 32) - 1;
        }

        return [$context, $link];
    }

    /**
     * The origins of those of $taints the calls entering $entry give it: origin => taint => the first call found giving
     * it that one, and the entry that call enters: $entry, or that of a call it is made in, and so on (see
     * linkToOrigin())
     *
     * @param array<int, array{array<string, array<int, int>>, array<int, array<int, int>>}> $known what getGivers()
     *        returned already, by entry
     * @param array<int, array<int, array{int, int}>> $inner_calls entry => taint => the call made in its walk that is
     *        given it, and the entry that one enters
     * @return array<string, array<int, array{int, int}>>
     * @psalm-external-mutation-free
     */
    private function getOriginsOfCalls(int $entry, int $taints, array &$known, array &$inner_calls): array
    {
        $origins = [];
        $searched = [$entry => $taints];
        $queue = [[$entry, $taints]];

        for ($i = 0; isset($queue[$i]); $i++) {
            [$entered, $searched_taints] = $queue[$i];
            [$callers_by_origin, $callers_by_context] = $known[$entered] ??= $this->getGivers($entered, $taints);

            foreach ($callers_by_origin as $origin => $callers) {
                foreach ($callers as $taint => $caller) {
                    if (($searched_taints & $taint) !== 0) {
                        $origins[$origin][$taint] ??= [$caller, $entered];
                    }
                }
            }

            foreach ($callers_by_context as $context => $callers) {
                $new_taints = 0;

                foreach ($callers as $taint => $caller) {
                    if (($searched_taints & $taint & ~($searched[$context] ?? 0)) !== 0) {
                        $new_taints |= $taint;
                        $inner_calls[$context][$taint] = [$caller, $entered];
                    }
                }

                if ($new_taints !== 0) {
                    $searched[$context] = ($searched[$context] ?? 0) | $new_taints;
                    $queue[] = [$context, $new_taints];
                }
            }
        }

        return $origins;
    }

    /**
     * The first calls entering $entry giving it each of $sought: by the origin of the taint, and for those the calls
     * keep from the call they are made in, by the entry of that one
     *
     * @return array{array<string, array<int, int>>, array<int, array<int, int>>}
     * @psalm-external-mutation-free
     */
    private function getGivers(int $entry, int $sought): array
    {
        $callers_by_origin = [];
        $callers_by_context = [];
        $kept_by_context = [];

        foreach ($this->getCallerStates($entry) as $caller) {
            $taints = $this->getPassedTaints($entry, $this->getUnionTaints($caller))
                & $sought
                & ~TaintShadows::INTERNAL;
            $context = ($this->state_keys[$caller] >> 32) - 1;

            if (!$this->isOutsideOfCalls($context)) {
                $kept = $taints & ~$this->state_added[$caller];
                $taints &= ~$kept;
                $kept &= ~($kept_by_context[$context] ?? 0);

                if ($kept !== 0) {
                    $kept_by_context[$context] = ($kept_by_context[$context] ?? 0) | $kept;

                    for ($taint = 1; $kept !== 0; $taint <<= 1) {
                        if (($kept & $taint) !== 0) {
                            $kept &= ~$taint;
                            $callers_by_context[$context][$taint] = $caller;
                        }
                    }
                }
            }

            for ($taint = 1; $taints !== 0; $taint <<= 1) {
                if (($taints & $taint) !== 0) {
                    $taints &= ~$taint;
                    $origin = $this->findOrigin($caller, 0, $this->getPassedFrom($entry, $taint), $this->sequence);
                    $callers_by_origin[$origin][$taint] ??= $caller;
                }
            }
        }

        return [$callers_by_origin, $callers_by_context];
    }

    /**
     * The caller link leading a trace on from the walk of $entry, reached through the calls of $link, to the call
     * $caller entering $entered that gives it $taint (see getOriginsOfCalls())
     *
     * @param array<int, array<int, array{int, int}>> $inner_calls
     * @psalm-external-mutation-free
     */
    private function linkToOrigin(
        int $entry,
        int $caller,
        int $entered,
        int $taint,
        int $link,
        array $inner_calls,
    ): int {
        $calls = [$caller];

        while ($entered !== $entry) {
            [$caller, $entered] = $inner_calls[$entered][$taint];
            $calls[] = $caller;
        }

        foreach (array_reverse($calls) as $caller) {
            $link = $this->getLink($caller, $link);
        }

        return $link;
    }

    /**
     * The taints that the calls entering $contexts may give a sink through a convergence
     *
     * @param list<int> $contexts
     * @psalm-external-mutation-free
     */
    private function getTaintsSunkByConvergences(array $contexts): int
    {
        $sunk_taints = 0;

        foreach ($this->getConvergencesOfCalls($contexts, [self::ALL_TAINTS]) as $convergence => $givers_by_taint) {
            foreach ($this->entry_sinks[$convergence] ?? [] as [$sink_id, , , $reaches]) {
                foreach ($reaches as [$state, , $kept, $added]) {
                    $kept &= $this->sink_taints[$sink_id] & ~$added & ~$this->state_added[$state];

                    foreach ($givers_by_taint as $taint => $_) {
                        $sunk_taints |= $kept & $taint;
                    }
                }
            }
        }

        return $sunk_taints;
    }

    /**
     * The convergences the flows of the walks $contexts of an entry go through where they would have stayed in the walk
     * but for MAX_FILTER_STATES, with the taints $taints_by_origin of its calls: convergence => taint => the state
     * giving it that one first
     *
     * @param list<int> $contexts
     * @param array<int> $taints_by_origin
     * @return array<int, array<int, int>>
     * @psalm-external-mutation-free
     */
    private function getConvergencesOfCalls(array $contexts, array $taints_by_origin): array
    {
        $all_taints = 0;

        foreach ($taints_by_origin as $taints) {
            $all_taints |= $taints;
        }

        $givers = [];
        $given = [];
        $queue = $all_taints === 0 ? [] : array_fill_keys($contexts, $all_taints);

        while ($queue) {
            $round = $queue;
            $queue = [];

            foreach ($round as $context => $taints) {
                $dependents = unpack('V*', $this->entry_taint_dependents[$context]);

                for ($i = 1, $count = count($dependents); $i < $count; $i += 2) {
                    $state = $dependents[$i];
                    $entry = $dependents[$i + 1];
                    $new_taints = $taints
                        & $this->state_kept[$state]
                        & ~$this->state_added[$state]
                        & ~($given[$entry] ?? 0);

                    if ($new_taints === 0
                        || $this->entry_kinds[$entry] !== self::ENTRY_CONVERGENCE
                        || isset($this->shared_state[$this->entry_nodes[$entry]])
                        || $this->isShared($this->entry_nodes[$entry])
                    ) {
                        continue;
                    }

                    $given[$entry] = ($given[$entry] ?? 0) | $new_taints;
                    $queue[$entry] = ($queue[$entry] ?? 0) | $new_taints;

                    for ($taint = 1; $new_taints !== 0; $taint <<= 1) {
                        if (($new_taints & $taint) !== 0) {
                            $new_taints &= ~$taint;
                            $givers[$entry][$taint] = $state;
                        }
                    }
                }
            }
        }

        return $givers;
    }

    /**
     * Which of the taints $taints of a flow into sink $sink_id are reported
     *
     * @psalm-mutation-free
     */
    private function getReportedTaints(string $sink_id, int $taints): int
    {
        foreach (self::LESS_GENERAL_TAINTS as $taint => $less_general_taints) {
            if (($taints & $taint) !== 0) {
                $taints &= ~$less_general_taints;
            }
        }

        // a compared string is a secret or user input whatever kinds of them reach it: one flow of each is enough
        // (see TaintFlowGraph::connectTimingComparisons())
        if ($this->graph->isTimingSink($sink_id)) {
            $secrets = $taints & TaintFlowGraph::COMPARED_SECRETS;
            $input_taints = $taints & ~TaintFlowGraph::COMPARED_SECRETS;
            $taints = ($secrets & -$secrets) | ($input_taints & -$input_taints);
        }

        // a flow into a parameter stack traces print is reported once whatever secrets it carries, as the first of
        // user secret, system secret and secret key, and once more if it carries personal data (see
        // TaintFlowGraph::reportTaintedFlow())
        if (DataFlowNode::isStackTrace($sink_id)) {
            $secrets = $taints & TaintFlowGraph::STACK_TRACE_SECRETS;
            $taints = ($secrets & -$secrets) | ($taints & ~TaintFlowGraph::STACK_TRACE_SECRETS);
        }

        return $taints;
    }

    /**
     * What identifies sink $sink_id in $reported_flows: each comparison is reported once at its location, with the
     * flows of its own operands
     *
     * @psalm-mutation-free
     */
    private function getSinkKey(string $sink_id): string
    {
        return $this->graph->isTimingSink($sink_id)
            ? $sink_id
            : TaintFlowGraph::getReportedId($sink_id, $this->codebase);
    }

    private function reportRecordedFlow(string $sink_id, int $state, int $link, int $taints, int $time): void
    {
        $taints = $this->getReportedTaints($sink_id, $taints);
        $sink = $this->table->decode($sink_id, $this->sinks[$sink_id]);
        $predecessor_id = $this->state_nodes[$state];

        $sink_key = $this->getSinkKey($sink_id);
        $predecessor_key = TaintFlowGraph::getReportedId($predecessor_id, $this->codebase);

        for ($taint = 1; $taints !== 0; $taint <<= 1) {
            if (($taints & $taint) === 0) {
                continue;
            }

            $taints &= ~$taint;

            // most flows are ones already reported: find their origin without building the whole trace
            $origin = TaintFlowGraph::getReportedId(
                $this->findOrigin($state, $link, $taint, $time),
                $this->codebase,
            );
            $reported = $this->reported_flows[$sink_key][$predecessor_key][$origin] ?? 0;

            if (($reported & $taint) !== 0) {
                continue;
            }

            $trace = $this->buildTrace($state, $link, $taint, false, $time);

            $this->reported_flows[$sink_key][$predecessor_key][$origin] = $reported | $taint
                | (self::LESS_GENERAL_TAINTS[$taint] ?? 0);

            $predecessor = null;

            foreach ($trace as [$id, $path_type]) {
                $row = $predecessor === null ? $this->sources[$id] ?? $this->getRow($id) : $this->getRow($id);

                if ($row === null) {
                    continue;
                }

                $node = $this->table->decode($id, $row);

                $predecessor = $predecessor === null
                    ? $node
                    : $node->withFlow(
                        $taint,
                        $predecessor,
                        $path_type === -1 ? [] : [$this->path_types[$path_type]],
                    );
            }

            if ($predecessor !== null) {
                $this->graph->reportTaintedFlow($predecessor, $sink, $taint, $this->config, $this->codebase);
            }
        }
    }

    /**
     * Keeps origin $origin for the positions of the current walk back (see $trace_positions), whose rest jumped to
     * the states of $trace_jumps after each, and then to those of the set $later_jumps (see $trace_jump_sets), and
     * made the decisions of $trace_untils after each, and then held before time $until
     *
     * @psalm-external-mutation-free
     */
    private function keepTraceOrigins(string $origin, int $later_jumps, int $until): void
    {
        $jumps = count($this->trace_jumps);
        $until_count = count($this->trace_untils);

        for ($i = count($this->trace_positions) - 1; $i >= 0; $i--) {
            [$position, $jumps_before, $untils_before] = $this->trace_positions[$i];

            for ($jump = $jumps_before; $jump < $jumps; $jump++) {
                $this->trace_jump_sets[] = ($this->trace_jumps[$jump] << 32) | $later_jumps;
                $later_jumps = count($this->trace_jump_sets) - 1;
            }

            for ($decision = $untils_before; $decision < $until_count; $decision++) {
                $until = min($until, $this->trace_untils[$decision]);
            }

            $jumps = $jumps_before;
            $until_count = $untils_before;

            $this->trace_origins[$position] = $origin;

            if ($later_jumps !== 0) {
                $this->trace_origin_jumps[$position] = $later_jumps;
            } else {
                unset($this->trace_origin_jumps[$position]);
            }

            if ($until !== PHP_INT_MAX) {
                $this->trace_origin_untils[$position] = $until;
            } else {
                unset($this->trace_origin_untils[$position]);
            }
        }
    }

    /**
     * A position of a walk back (see buildTrace()) packed in an int: state, which taints it follows, taint, and the
     * id of the context and stack of calls (see $call_stacks) it is in, or null if it doesn't fit, or if the rest
     * of the walk depends on $before too: when a reach of the state came at or after it
     *
     * @psalm-external-mutation-free
     */
    private function getTracePosition(
        int $state,
        int $which,
        int $taint,
        int $context,
        int $calls,
        int $before,
    ): ?int {
        $later_reach_count = $this->countLaterReaches($state);
        $last_sequence = $later_reach_count === 0
            ? ($this->state_firsts[$state] & 0xFFFFFFFF)
            : $this->getLaterReachSequence($state, $later_reach_count - 1);

        if (($before !== PHP_INT_MAX && $before <= $last_sequence) || $state >= 1 << 25 || $calls >= 1 << 31) {
            return null;
        }

        $frame = $this->trace_frames[self::packKey($context + 1, $calls, 31)] ??= count($this->trace_frames);

        if ($frame >= 1 << 30) {
            return null;
        }

        return self::packKey(($frame << 8) | ($which << 6) | self::getTaintIndex($taint), $state, 25);
    }

    /**
     * $high (less than 2^38) and $low (less than 2^$low_bits) packed in an int, with $high mixed into its low bits:
     * PHP spreads int keys over the buckets of an array by their lowest bits alone, so the keys of the same $low
     * would all go into one bucket, and every lookup and insert would go through all of them
     *
     * @psalm-pure
     */
    private static function packKey(int $high, int $low, int $low_bits): int
    {
        return ($high << $low_bits) | ($low ^ ((($high * 0x5BD1E9) >> 13) & ((1 << $low_bits) - 1)));
    }

    /**
     * The origin kept for position $position (see $trace_origins) that holds for a walk back made for time $time
     * that already jumped to the states of $jumped, if any
     *
     * @param array<int, true> $jumped
     * @psalm-mutation-free
     */
    private function getKnownOrigin(int $position, int $time, array $jumped): ?string
    {
        $origin = $this->trace_origins[$position] ?? null;

        if ($origin === null || ($this->trace_origin_untils[$position] ?? PHP_INT_MAX) <= $time) {
            return null;
        }

        $set = $this->trace_origin_jumps[$position] ?? 0;

        while ($set !== 0) {
            if (isset($jumped[$this->trace_jump_sets[$set] >> 32])) {
                return null;
            }

            $set = $this->trace_jump_sets[$set] & 0xFFFFFFFF;
        }

        return $origin;
    }

    /**
     * The index of the bit of taint $taint
     *
     * @psalm-pure
     */
    private static function getTaintIndex(int $taint): int
    {
        $index = 0;

        while ($taint > 1) {
            $taint >>= 1;
            $index++;
        }

        return $index;
    }

    /**
     * Whether state $state is a link of a chain for a walk back that got to it before sequence number $before: one
     * that goes on to the state it was first reached from, whatever taint it follows, the calls it is in, and the
     * time it is made for. That's a state no other reach of which came before (those that gave it more taints after
     * don't count for this walk), reached from a state, not leaving any call, and not the root of a body walk. It
     * stays one: the reaches that come later come after $before. Most states are.
     *
     * @psalm-mutation-free
     */
    private function isChainLink(int $state, int $before): bool
    {
        if ($state === -1
            || $this->isRoot($state)
            || isset($this->state_links[$state])
            || $this->state_firsts[$state] >> 32 === 0
        ) {
            return false;
        }

        return !isset($this->later_reaches[$state]) || $this->getLaterReachSequence($state, 0) >= $before;
    }

    /**
     * The last link of the chain (see isChainLink()) a walk back from the first reach of state $state goes through,
     * or $state if its predecessor isn't one: the walk goes on from its predecessor, before its sequence number.
     * That depends on nothing that changes, so it holds during the walk too (see $chain_lasts and $chain_added).
     *
     * @psalm-external-mutation-free
     */
    private function getChainLast(int $state): int
    {
        if (isset($this->chain_lasts[$state])) {
            return $this->chain_lasts[$state];
        }

        // the states whose predecessor is a link, in the order of the walk
        $reached = [];
        $last = $state;
        $added = self::ALL_TAINTS;

        while ($this->isChainLink(
            ($this->state_firsts[$last] >> 32) - 1,
            $this->state_firsts[$last] & 0xFFFFFFFF,
        )) {
            $reached[] = $last;
            $last = ($this->state_firsts[$last] >> 32) - 1;

            if (isset($this->chain_lasts[$last])) {
                $added = $this->chain_added[$last] ?? self::ALL_TAINTS;
                $last = $this->chain_lasts[$last];

                break;
            }
        }

        for ($i = count($reached) - 1; $i >= 0; $i--) {
            $link = ($this->state_firsts[$reached[$i]] >> 32) - 1;

            // an added taint the state the link goes back to didn't add yet was added by the edge (see buildTrace())
            if ($this->state_path_types[$link] !== -1) {
                $added &= $this->getAddedBefore(
                    ($this->state_firsts[$link] >> 32) - 1,
                    $this->state_firsts[$link] & 0xFFFFFFFF,
                );
            }

            $this->chain_lasts[$reached[$i]] = $last;

            if ($added !== self::ALL_TAINTS) {
                $this->chain_added[$reached[$i]] = $added;
            }
        }

        return $last;
    }

    /**
     * The taints state $state added before sequence number $before (see findReach())
     *
     * @psalm-mutation-free
     */
    private function getAddedBefore(int $state, int $before): int
    {
        if (($this->state_firsts[$state] & 0xFFFFFFFF) >= $before) {
            return 0;
        }

        $later_reaches = $this->later_reaches[$state] ?? [];
        $count = count($later_reaches);
        $later_added = 0;
        $added_before = 0;

        for ($i = 0; $i < $count; $i += self::LATER_REACH_SIZE) {
            $later_added |= $later_reaches[$i + 5];

            if ($later_reaches[$i + 3] < $before) {
                $added_before |= $later_reaches[$i + 5];
            }
        }

        return ($this->state_added[$state] & ~$later_added) | $added_before;
    }

    /**
     * Rebuilds the steps (node id and type of the edge it was reached through) of a flow of taint $taint
     * from its origin to state $state, seen through the calls of $link, as of time $time (see $sequence): as the
     * graph was when the flow reached its sink.
     *
     * Each state remembers the state it was first reached from, and those that gave it more taints later
     * on. Going back from $state, the trace follows the one that gave it $taint, and whether that taint is
     * one the state keeps of the call entering its context, or one it adds (see $state_kept): a trace
     * leaving the root of the body walk of an entry through a kept taint goes on with the call it was
     * entered by. That's the innermost call it left (a flow reported through the calls entering a body walk,
     * or that left it through them) if any, else the first call to enter it.
     *
     * With $stable_origin, returns no trace if later taints could change its origin, and else its first step
     * alone: it skips the links of chains (see getChainLast()).
     *
     * @return list<array{string, int}>
     * @psalm-external-mutation-free
     */
    private function buildTrace(
        int $state,
        int $link,
        int $taint,
        bool $stable_origin = false,
        int $time = PHP_INT_MAX,
    ): array {
        // the stack of calls the trace is in (see $call_stacks)
        $calls = $this->pushCalls(0, $link);

        // the context the trace entered the walk it is in through: the filter whose calls it comes from
        $context = ($this->state_keys[$state] >> 32) - 1;
        $jumped = [];
        $this->trace_untils = [];

        $which = $this->findReachAt($state, $taint, self::TRACE_ADDED, PHP_INT_MAX, $time) !== self::NO_REACH
            ? self::TRACE_ADDED
            : self::TRACE_KEPT;
        $before = PHP_INT_MAX;
        $steps = [];

        while (true) {
            // An added edge can trace an arbitrary incoming taint. Its origin may change when a call gets more
            // taints, so it can't identify interchangeable callers (see getSinkCallerTaints()).
            if ($stable_origin && $which === self::TRACE_ANY) {
                return [];
            }

            if ($this->isTraceRoot($state, $taint, $which, $before, $time)) {
                $left = $this->leaveRoot($state, $calls, $context, $taint, $time, $stable_origin);

                if ($left === null) {
                    return [];
                }

                $taint = $this->getPassedFrom(($this->state_keys[$state] >> 32) - 1, $taint);
                [$state, $calls] = $left;
                $context = ($this->state_keys[$state] >> 32) - 1;
                $before = PHP_INT_MAX;

                // back to a call the trace already left (going after a taint a convergence got first from
                // somewhere else, see findTaintCaller()): it ends there rather than loop
                if (isset($jumped[$state])) {
                    $steps[] = [$this->state_nodes[$state], -1];

                    break;
                }

                $jumped[$state] = true;

                if ($which !== self::TRACE_ANY) {
                    $which = $this->getTraced($state, $taint, $before, $time);
                }

                continue;
            }

            [$predecessor, $link, $path_type, $sequence] = $this->getReach(
                $state,
                $this->findReachAt($state, $taint, $which, $before, $time),
            );

            if ($predecessor === -1) {
                $steps[] = [$this->state_nodes[$state], -1];

                break;
            }

            if ($path_type !== -1 && !$stable_origin) {
                $to_id = $this->state_nodes[$state];
                $skipped_id = $this->getSkippedChain($this->state_nodes[$predecessor], $to_id);

                if ($skipped_id === null) {
                    $steps[] = [$to_id, $path_type];
                } else {
                    // the edge skips a chain of pass-through nodes (see contractPassThroughNodes())
                    $skipped_steps = [[$skipped_id, $path_type]];

                    for (; $skipped_id !== $to_id; $skipped_id = $this->pass_through_next[$skipped_id]) {
                        $skipped_steps[] = [
                            $this->pass_through_next[$skipped_id],
                            $this->pass_through_path_types[$skipped_id],
                        ];
                    }

                    for ($i = count($skipped_steps) - 1; $i >= 0; $i--) {
                        $steps[] = $skipped_steps[$i];
                    }
                }
            }

            $which = $this->getTracedAfterStep($predecessor, $link, $path_type, $sequence, $taint, $which, $time);

            // the flow left the body walk of the calls of $link
            $calls = $this->pushCalls($calls, $link);

            // without the steps, the trace skips the links of the chain it goes on through, if any
            $last = $stable_origin && $sequence === ($this->state_firsts[$state] & 0xFFFFFFFF)
                ? $this->getChainLast($state)
                : $state;

            if ($last !== $state) {
                $which = $this->getTracedPastChain($state, $taint, $which);
                $predecessor = ($this->state_firsts[$last] >> 32) - 1;
                $sequence = $this->state_firsts[$last] & 0xFFFFFFFF;
            }

            $state = $predecessor;
            $before = $sequence;
        }

        return array_reverse($steps);
    }

    /**
     * The origin of the trace of a flow of taint $taint to state $state, seen through the calls of $link, as of time
     * $time: the first step of buildTrace(), found without building the rest. Skips the links of chains (see
     * getChainLast()), and shares what it finds with the other walks back made after it (see $trace_origins): only
     * once the walk is done, as it reads what changes during the walk, and for times in order.
     *
     * @psalm-external-mutation-free
     */
    private function findOrigin(int $state, int $link, int $taint, int $time): string
    {
        $calls = $this->pushCalls(0, $link);
        $context = ($this->state_keys[$state] >> 32) - 1;
        $jumped = [];
        $this->trace_untils = [];

        $which = $this->findReachAt($state, $taint, self::TRACE_ADDED, PHP_INT_MAX, $time) !== self::NO_REACH
            ? self::TRACE_ADDED
            : self::TRACE_KEPT;
        $before = PHP_INT_MAX;
        $this->trace_positions = [];
        $this->trace_jumps = [];

        // whether the walk just left a body walk or went into one: where many walks meet (see $trace_origins)
        $keeps_position = false;

        while (true) {
            // From here on, the walk depends on the graph as of $time, on this position, and on the states it
            // already jumped to only where it jumps to one of them again.
            $known = $keeps_position
                ? $this->lookUpOrigin($state, $which, $taint, $context, $calls, $before, $time, $jumped)
                : null;

            if ($known !== null) {
                return $known;
            }

            $keeps_position = false;

            if ($this->isTraceRoot($state, $taint, $which, $before, $time)) {
                $left = $this->leaveRoot($state, $calls, $context, $taint, $time, false);

                if ($left !== null) {
                    $taint = $this->getPassedFrom(($this->state_keys[$state] >> 32) - 1, $taint);
                    [$state, $calls] = $left;
                }

                $context = ($this->state_keys[$state] >> 32) - 1;
                $before = PHP_INT_MAX;

                // where it ends rather than loop depends on where the walk had been: none of its positions are kept
                if (isset($jumped[$state])) {
                    return $this->state_nodes[$state];
                }

                $jumped[$state] = true;
                $this->trace_jumps[] = $state;
                $keeps_position = true;

                if ($which !== self::TRACE_ANY) {
                    $which = $this->getTraced($state, $taint, $before, $time);
                }

                continue;
            }

            [$predecessor, $link, $path_type, $sequence] = $this->getReach(
                $state,
                $this->findReachAt($state, $taint, $which, $before, $time),
            );

            if ($predecessor === -1) {
                $this->keepTraceOrigins($this->state_nodes[$state], 0, PHP_INT_MAX);

                return $this->state_nodes[$state];
            }

            $which = $this->getTracedAfterStep($predecessor, $link, $path_type, $sequence, $taint, $which, $time);

            if ($link !== 0) {
                // the flow left the body walk of the calls of $link
                $calls = $this->pushCalls($calls, $link);
                $keeps_position = true;
            }

            $last = $sequence === ($this->state_firsts[$state] & 0xFFFFFFFF) ? $this->getChainLast($state) : $state;

            if ($last !== $state) {
                $which = $this->getTracedPastChain($state, $taint, $which);
                $predecessor = ($this->state_firsts[$last] >> 32) - 1;
                $sequence = $this->state_firsts[$last] & 0xFFFFFFFF;
            }

            $state = $predecessor;
            $before = $sequence;
        }
    }

    /**
     * The call a walk back leaving the root of a body walk at state $state, in context $context and the stack of
     * calls $calls (see $call_stacks), goes on with, and the stack of the calls it is still in; or null if that
     * could change later, with $stable_origin (see buildTrace())
     *
     * @return array{int, int}|null
     * @psalm-external-mutation-free
     */
    private function leaveRoot(
        int $state,
        int $calls,
        int $context,
        int $taint,
        int $time,
        bool $stable_origin,
    ): ?array {
        if ($calls !== 0) {
            $caller = $this->call_stacks[$calls] >> 32;
            $calls = $this->call_stacks[$calls] & 0xFFFFFFFF;
        } else {
            $caller = $this->getRootCaller($state, $context, $taint, $time, $stable_origin);

            if ($caller === null) {
                return null;
            }
        }

        // A kept taint of a nested caller may later get an added origin, which getTraced() would prefer.
        if ($stable_origin
            && $this->state_keys[$caller] >> 32 !== 0
            && ($this->state_added[$caller] & $this->getPassedFrom(($this->state_keys[$state] >> 32) - 1, $taint)) === 0
        ) {
            return null;
        }

        return [$caller, $calls];
    }

    /**
     * Whether a walk back at state $state, following taint $taint as one of the taints $which, before sequence
     * number $before, as of time $time, is at the root of a body walk it leaves (see buildTrace())
     *
     * @psalm-external-mutation-free
     */
    private function isTraceRoot(int $state, int $taint, int $which, int $before, int $time): bool
    {
        return $this->isRoot($state)
            && ($which !== self::TRACE_ADDED
                || $this->findReachAt($state, $taint, $which, $before, $time) === self::NO_REACH);
    }

    /**
     * The call a walk back leaving the root of body walk $state in context $context, outside of any call it left,
     * goes on with (see buildTrace()), as of time $time: one of the flows entering the walk with taint $taint,
     * through the filter of it the walk came; or null if that could change later, with $stable_origin.
     *
     * @psalm-external-mutation-free
     */
    private function getRootCaller(int $state, int $context, int $taint, int $time, bool $stable_origin): ?int
    {
        $entry = ($this->state_keys[$state] >> 32) - 1;
        $through_filter = $context !== -1 && $this->entry_bases[$context] === $entry;

        if ($stable_origin && (($this->entry_taints[$through_filter ? $context : $entry] ?? 0) & $taint) === 0) {
            return null;
        }

        return ($through_filter ? $this->findTaintCaller($context, $taint, $time) : null)
            ?? $this->findTaintCaller($entry, $taint, $time)
            ?? ($this->state_firsts[$state] >> 32) - 1;
    }

    /**
     * The origin kept for the position of a walk back made for time $time that already jumped to the states of
     * $jumped (see getTracePosition() for the rest), if any (see $trace_origins), which it keeps for the positions of
     * that walk too; else that position is one of them
     *
     * @param array<int, true> $jumped
     * @psalm-external-mutation-free
     */
    private function lookUpOrigin(
        int $state,
        int $which,
        int $taint,
        int $context,
        int $calls,
        int $before,
        int $time,
        array $jumped,
    ): ?string {
        $position = $this->getTracePosition($state, $which, $taint, $context, $calls, $before);

        if ($position === null) {
            return null;
        }

        $origin = $this->getKnownOrigin($position, $time, $jumped);

        if ($origin === null) {
            $this->trace_positions[] = [$position, count($this->trace_jumps), count($this->trace_untils)];

            return null;
        }

        $this->keepTraceOrigins(
            $origin,
            $this->trace_origin_jumps[$position] ?? 0,
            $this->trace_origin_untils[$position] ?? PHP_INT_MAX,
        );

        return $origin;
    }

    /**
     * The state, caller link, type of edge and sequence number of reach $reach of state $state (see findReach()):
     * its first reach for FIRST_REACH, and also for NO_REACH
     *
     * @return array{int, int, int, int}
     * @psalm-mutation-free
     */
    private function getReach(int $state, int $reach): array
    {
        if ($reach < 0) {
            return [
                ($this->state_firsts[$state] >> 32) - 1,
                $this->state_links[$state] ?? 0,
                $this->state_path_types[$state],
                $this->state_firsts[$state] & 0xFFFFFFFF,
            ];
        }

        $later_reaches = $this->later_reaches[$state];
        $offset = $reach * self::LATER_REACH_SIZE;

        return [
            $later_reaches[$offset],
            $later_reaches[$offset + 1],
            $later_reaches[$offset + 2],
            $later_reaches[$offset + 3],
        ];
    }

    /**
     * Which taints a walk back following $taint as one of the taints $which follows it as once it took the reach
     * from state $predecessor through caller link $link, edge type $path_type, with sequence number $sequence, as
     * of time $time (see buildTrace())
     *
     * @psalm-external-mutation-free
     */
    private function getTracedAfterStep(
        int $predecessor,
        int $link,
        int $path_type,
        int $sequence,
        int $taint,
        int $which,
        int $time,
    ): int {
        if ($which !== self::TRACE_ADDED) {
            return $which;
        }

        // the flow left the body walk of the calls of $link: what it adds is added in that walk, or kept of the call
        // (and added before it), or added by the edge it took past it
        if ($link !== 0) {
            return $this->getTraced($predecessor, $taint, $sequence, $time);
        }

        // the edge added it
        return $path_type !== -1
            && $this->findReachAt($predecessor, $taint, self::TRACE_ADDED, $sequence, $time) === self::NO_REACH
            ? self::TRACE_ANY
            : $which;
    }

    /**
     * Which taints a walk back following $taint as one of the taints $which follows it as past the chain the
     * predecessor of state $state is a link of (see getChainLast())
     *
     * @psalm-mutation-free
     */
    private function getTracedPastChain(int $state, int $taint, int $which): int
    {
        return $which === self::TRACE_ADDED && (($this->chain_added[$state] ?? self::ALL_TAINTS) & $taint) === 0
            // an edge on the way added it
            ? self::TRACE_ANY
            : $which;
    }

    /**
     * The flow entering entry $entry that gave it taint $taint first, or else the first flow entering it, or
     * null if none did yet, as of time $time (see findReachAt() for $trace_untils).
     *
     * Following those, a trace leaves each walk for one that got the taint earlier, so it ends.
     *
     * @psalm-external-mutation-free
     */
    private function findTaintCaller(int $entry, int $taint, int $time): ?int
    {
        // each taint of an entry is given by one of them
        $taint_callers = unpack('q*', $this->entry_taint_callers[$entry]);

        for ($i = 1, $count = count($taint_callers); $i < $count; $i += 3) {
            if (($taint_callers[$i + 1] & $taint) !== 0) {
                $at = $taint_callers[$i + 2];

                if ($at < $time) {
                    return $taint_callers[$i];
                }

                $this->trace_untils[] = $at + 1;

                break;
            }
        }

        $at = $this->entry_first_caller_times[$entry] ?? null;

        if ($at === null) {
            return null;
        }

        if ($at < $time) {
            return $this->entry_first_callers[$entry];
        }

        $this->trace_untils[] = $at + 1;

        return null;
    }

    /**
     * Which taints of state $state $taint came from before sequence number $before, as of time $time (see
     * findReachAt() for $trace_untils)
     *
     * @psalm-external-mutation-free
     */
    private function getTraced(int $state, int $taint, int $before, int $time): int
    {
        if ($this->findReachAt($state, $taint, self::TRACE_ADDED, $before, $time) !== self::NO_REACH) {
            return self::TRACE_ADDED;
        }

        if ($this->findReachAt($state, $taint, self::TRACE_KEPT, $before, $time) !== self::NO_REACH) {
            return self::TRACE_KEPT;
        }

        return self::TRACE_ANY;
    }

    /**
     * The stack of calls $calls (see $call_stacks), with the calls of $link on top
     *
     * @psalm-external-mutation-free
     */
    private function pushCalls(int $calls, int $link): int
    {
        if ($link === 0) {
            return $calls;
        }

        if (isset($this->call_stack_pushes[$calls][$link])) {
            return $this->call_stack_pushes[$calls][$link];
        }

        $pushed = $calls;

        // a link starts with the outermost call: the innermost one ends up on top
        for ($next = $link; $next !== 0;) {
            $caller = $this->links[$next] >> 32;
            $next = $this->links[$next] & 0xFFFFFFFF;
            $key = self::packKey($caller, $pushed, 32);

            if (!isset($this->call_stack_ids[$key])) {
                $this->call_stack_ids[$key] = count($this->call_stacks);
                $this->call_stacks[] = ($caller << 32) | $pushed;
            }

            $pushed = $this->call_stack_ids[$key];
        }

        return $this->call_stack_pushes[$calls][$link] = $pushed;
    }

    /**
     * findReach() as of time $time: what was there before the reaches since, whose sequence numbers are $time or
     * more. Each taint comes to a state (as one of the taints $which) through one reach, so the reach found then is
     * the one found now if that one came before, and none else. When the answer is none and would be that reach
     * from some time on, records that time in $trace_untils: walks back made for later times, which see all the
     * reaches this one saw (see $trace_origins), decide the same before it only.
     *
     * @psalm-external-mutation-free
     */
    private function findReachAt(int $state, int $taint, int $which, int $before, int $time): int
    {
        if ($before < $time) {
            return $this->findReach($state, $taint, $which, $before);
        }

        $reach = $this->findReach($state, $taint, $which, PHP_INT_MAX);

        if ($reach === self::NO_REACH) {
            return $reach;
        }

        $sequence = $reach === self::FIRST_REACH
            ? ($this->state_firsts[$state] & 0xFFFFFFFF)
            : $this->getLaterReachSequence($state, $reach);

        if ($sequence < $time) {
            return $reach;
        }

        $this->trace_untils[] = $sequence + 1;

        return self::NO_REACH;
    }

    /**
     * How state $state was reached, before sequence number $before, by a flow giving it $taint (as one of the taints
     * $which): FIRST_REACH, the index of a later reach in $later_reaches, or NO_REACH if none did
     *
     * @psalm-mutation-free
     */
    private function findReach(int $state, int $taint, int $which, int $before): int
    {
        if (($this->state_firsts[$state] & 0xFFFFFFFF) >= $before) {
            return self::NO_REACH;
        }

        if ($which === self::TRACE_ANY) {
            return self::FIRST_REACH;
        }

        // each taint comes to a state once, as a kept or as an added one
        $offset = $which === self::TRACE_KEPT ? 4 : 5;
        $later_reaches = $this->later_reaches[$state] ?? [];
        $count = count($later_reaches);

        for ($i = 0; $i < $count; $i += self::LATER_REACH_SIZE) {
            if (($later_reaches[$i + $offset] & $taint) !== 0) {
                return $later_reaches[$i + 3] < $before ? intdiv($i, self::LATER_REACH_SIZE) : self::NO_REACH;
            }
        }

        $taints = $which === self::TRACE_KEPT ? $this->state_kept[$state] : $this->state_added[$state];

        return ($taints & $taint) !== 0 ? self::FIRST_REACH : self::NO_REACH;
    }

    /**
     * How many times state $state got more taints (see $later_reaches)
     *
     * @psalm-mutation-free
     */
    private function countLaterReaches(int $state): int
    {
        return isset($this->later_reaches[$state])
            ? intdiv(count($this->later_reaches[$state]), self::LATER_REACH_SIZE)
            : 0;
    }

    /** @psalm-mutation-free */
    private function getLaterReachSequence(int $state, int $index): int
    {
        return $this->later_reaches[$state][$index * self::LATER_REACH_SIZE + 3];
    }
}
