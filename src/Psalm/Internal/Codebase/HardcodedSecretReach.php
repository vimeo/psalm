<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\NodeTable;
use Psalm\Internal\DataFlow\Path;
use Psalm\Type\TaintKind;

use function array_key_exists;
use function array_pop;
use function is_array;
use function is_string;
use function strlen;
use function strpos;
use function substr;

/**
 * The nodes from which a flow of a value written in the code (see HardcodedSecrets) can reach one of the few sinks of
 * keys, found backwards from those sinks, as the resolution walks the graph (see TaintFlowResolution::walk()) but
 * matching each call with its returns: the resolution of those flows only takes the edges between them (see
 * TaintFlowGraph::connectSinksAndSources()).
 *
 * The search from the sinks back over the edges and over the links between the specialized and unspecialized nodes,
 * which the resolution starts from (see TaintFlowResolution::prepareGraph()), reaches each parameter of a function-like
 * whose return reaches a sink from any of its call sites, and so the arguments of all of them: nearly every string
 * written in the code, through a function returning one of its arguments. Here, a flow is followed back into the body
 * of a call from the return at its site (a specialized node, see TaintFlowGraph::$specializations), and out of the body
 * only to the parameters of that same site: a flow entering the body through another site doesn't leave through this
 * one. The resolution leaves the calls, so that a flow goes on to every call site of the returns it then reaches, at
 * the properties, the global variables and the shared state (see TaintFlowResolution::walk()), at an exit of another
 * function-like (see TaintFlowResolution::isExitOfEntered()), at an exit of an impure function-like, and outside of
 * any call: so does this search, and whatever flow the resolution follows to a sink through such a place is found here
 * too. Only the flows of a call through the return of another call of the same function-like aren't: the resolution
 * follows those where many flows converge (see TaintFlowResolution::enterConvergence()), but no value takes them.
 *
 * A node is found:
 * - free: a flow reaching it outside of any call, leaving through every call site of the returns it reaches, reaches a
 *   sink. The flows start from the sources there.
 * - descending: a flow reaching it in the body of a call reaches a sink in that body, in the bodies of the calls it
 *   makes, or past a place where it leaves the calls, without leaving through a return of the call. A flow reaching it
 *   anywhere does then.
 * - balanced, for an exit (a return, an out parameter): a flow reaching it in the body of a call reaches that exit of
 *   the call, and the sink then depends on its site.
 *
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-refs
 */
final class HardcodedSecretReach
{
    private const FREE = 0;
    private const DESCENDING = 1;

    /**
     * The most nodes found balanced for an exit: past them, the flows reaching it go on through calls that aren't
     * specialized, to the bodies of the function-likes making them, and the exit is found descending instead
     */
    private const MAX_BALANCED = 4096;

    /** @var array<string, true> */
    private array $free = [];

    /** @var array<string, true> */
    private array $descending = [];

    /**
     * Node id => the exits it is found balanced for
     *
     * @var array<string, array<string, true>>
     */
    private array $balanced = [];

    /**
     * Unspecialized id => (specialization key => the specialized node without edges a call site enters it through)
     *
     * @var array<string, array<string, string>>
     */
    private array $entries = [];

    /**
     * Exit id => the unspecialized entries of the function-like it is an exit of, found balanced for it: what a flow
     * reaching the return at a site has, the parameters of that site have
     *
     * @var array<string, array<string, true>>
     */
    private array $matched_entries = [];

    /**
     * Exit id => the unspecialized entries found balanced for it that the resolution leaves the calls of at it: of
     * another function-like, or of an impure one
     *
     * @var array<string, array<string, true>>
     */
    private array $leaving_entries = [];

    /**
     * Exit id => (specialization key => the specialized node of the exit at that call site)
     *
     * @var array<string, array<string, string>>
     */
    private array $return_sites = [];

    /**
     * Exit id => the number of nodes found balanced for it, or null past MAX_BALANCED
     *
     * @var array<string, ?int>
     */
    private array $balanced_counts = [];

    /** @var array<string, bool> */
    private array $leaves_calls = [];

    /** @var array<string, array{string, string}|false> */
    private array $splits = [];

    /** @var list<array{string, self::FREE|self::DESCENDING|string}> */
    private array $queue = [];

    /**
     * @param array<string, array<string, Path>> $forward_edges
     * @param array<string, string|list<string>> $reverse
     * @param array<string, string|DataFlowNode> $nodes
     * @param array<string, string|DataFlowNode> $sources
     * @param array<string, array<string, string>> $specializations
     * @param array<string, true> $despecialized_calls
     * @param array<string, true> $impure_functions
     * @param array<string, true> $shared_state
     */
    private function __construct(
        private readonly array $forward_edges,
        private readonly array $reverse,
        private readonly array $nodes,
        private readonly array $sources,
        private readonly array $specializations,
        private readonly array $despecialized_calls,
        private readonly array $impure_functions,
        private readonly array $shared_state,
        private readonly NodeTable $table,
        private readonly bool $is_taint_added,
    ) {
    }

    /**
     * The nodes from which a flow of a value written in the code can reach one of $sinks, and those the flows of the
     * sources free there
     *
     * @param array<string, array<string, Path>> $forward_edges
     * @param array<string, string|DataFlowNode> $nodes
     * @param array<string, string|DataFlowNode> $sources
     * @param array<string, string|DataFlowNode> $sinks
     * @param array<string, array<string, string>> $specializations
     * @param array<string, true> $despecialized_calls
     * @param array<string, true> $impure_functions
     * @param array<string, true> $shared_state
     * @return array<string, true>
     * @psalm-pure
     */
    public static function find(
        array $forward_edges,
        array $nodes,
        array $sources,
        array $sinks,
        array $specializations,
        array $despecialized_calls,
        array $impure_functions,
        array $shared_state,
        NodeTable $table,
    ): array {
        /** @var array<string, string|list<string>> $reverse */
        $reverse = [];
        // an edge removing the taint stops the flows, unless another adds it back
        $is_taint_added = false;

        foreach ($forward_edges as $from_id => $destinations) {
            foreach ($destinations as $to_id => $path) {
                if (($path->added_taints & TaintKind::HARDCODED_SECRET) !== 0) {
                    $is_taint_added = true;
                }

                if (!isset($reverse[$to_id])) {
                    $reverse[$to_id] = $from_id;
                } elseif (is_array($reverse[$to_id])) {
                    $reverse[$to_id][] = $from_id;
                } else {
                    $reverse[$to_id] = [$reverse[$to_id], $from_id];
                }
            }
        }

        return (new self(
            $forward_edges,
            $reverse,
            $nodes,
            $sources,
            $specializations,
            $despecialized_calls,
            $impure_functions,
            $shared_state,
            $table,
            $is_taint_added,
        ))->search($sinks);
    }

    /**
     * @param array<string, string|DataFlowNode> $sinks
     * @return array<string, true>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function search(array $sinks): array
    {
        // a call site enters the body of a call through a specialized node without edges an argument flows into
        foreach ($this->reverse as $id => $_) {
            if (!isset($this->forward_edges[$id])) {
                $split = $this->split($id);

                if ($split !== null) {
                    $this->entries[$split[0]][$split[1]] = $id;
                }
            }
        }

        foreach ($sinks as $id => $_) {
            $this->setDescending($id);
        }

        while ($this->queue) {
            [$id, $mode] = array_pop($this->queue);
            $this->process($id, $mode);
        }

        $found = $this->free + $this->descending;

        foreach ($this->balanced as $id => $_) {
            $found[$id] = true;
        }

        return $found;
    }

    /**
     * @param self::FREE|self::DESCENDING|string $mode
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function process(string $id, int|string $mode): void
    {
        if (is_string($mode) && !isset($this->balanced_counts[$mode])) {
            return;
        }

        if ($this->leavesCalls($id)) {
            // the resolution leaves the calls there: whatever a flow reaching it free reaches, any flow does
            if ($mode === self::FREE) {
                $this->setDescending($id);
            }

            if ($mode !== self::DESCENDING) {
                return;
            }
        }

        foreach ((array) ($this->reverse[$id] ?? []) as $from_id) {
            if (!$this->is_taint_added
                && ($this->forward_edges[$from_id][$id]->removed_taints & TaintKind::HARDCODED_SECRET) !== 0
            ) {
                continue;
            }

            $this->set($from_id, $mode);
        }

        // the return of a call at its site: the flows of the body reaching the exit leave through it
        $split = $this->split($id);

        if ($split !== null
            && !isset($this->forward_edges[$split[0]])
            && isset($this->specializations[$split[0]][$split[1]])
        ) {
            [$exit_id, $specialization_key] = $split;
            $this->return_sites[$exit_id][$specialization_key] = $id;

            if ($mode === self::FREE) {
                // outside of any call, a flow reaching the exit leaves through every call site
                $this->set($exit_id, self::FREE);
            }

            $this->set($exit_id, $exit_id);

            foreach ($this->matched_entries[$exit_id] ?? [] as $entry_id => $_) {
                if (isset($this->entries[$entry_id][$specialization_key])) {
                    $this->set($this->entries[$entry_id][$specialization_key], $mode);
                }
            }
        }

        if ($mode === self::FREE && isset($this->leaving_entries[$id])) {
            foreach ($this->leaving_entries[$id] as $entry_id => $_) {
                $this->setDescending($entry_id);
            }
        }

        if (!isset($this->entries[$id])) {
            return;
        }

        // the body of a call entered through its specialized nodes without edges
        if ($mode === self::FREE) {
            // outside of any call, a despecialized call is entered as an unspecialized one, outside of any call
            foreach ($this->entries[$id] as $specialization_key => $entry_id) {
                if (isset($this->despecialized_calls[$specialization_key])) {
                    $this->set($entry_id, self::FREE);
                }
            }
        } elseif ($mode === self::DESCENDING) {
            foreach ($this->entries[$id] as $entry_id) {
                $this->setDescending($entry_id);
            }
        } else {
            $this->enterBalanced($id, $mode);
        }
    }

    /**
     * Unspecialized entry $entry_id of a call is found balanced for exit $exit_id
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function enterBalanced(string $entry_id, string $exit_id): void
    {
        $is_matched = $this->isExitOf($exit_id, $entry_id);

        if ($is_matched && !isset($this->matched_entries[$exit_id][$entry_id])) {
            $this->matched_entries[$exit_id][$entry_id] = true;

            foreach ($this->return_sites[$exit_id] ?? [] as $specialization_key => $site_id) {
                $specialized_entry_id = $this->entries[$entry_id][$specialization_key] ?? null;

                if ($specialized_entry_id === null) {
                    continue;
                }

                if (isset($this->free[$site_id])) {
                    $this->set($specialized_entry_id, self::FREE);
                }

                if (isset($this->descending[$site_id])) {
                    $this->setDescending($specialized_entry_id);
                }

                foreach ($this->balanced[$site_id] ?? [] as $balanced_exit_id => $_) {
                    $this->set($specialized_entry_id, $balanced_exit_id);
                }
            }
        }

        $function_id = DataFlowNode::getFunctionLikeOfArgument($entry_id) ?? $entry_id;

        if ((!$is_matched || isset($this->impure_functions[$function_id]))
            && !isset($this->leaving_entries[$exit_id][$entry_id])
        ) {
            // the resolution leaves the calls at the exit: the flows go on through every call site
            $this->leaving_entries[$exit_id][$entry_id] = true;

            if (isset($this->free[$exit_id])) {
                $this->setDescending($entry_id);
            }
        }
    }

    /**
     * Whether $exit_id is an exit of the function-like $entry_id is an entry of: both have a specialized node at a
     * call site (see TaintFlowResolution::isExitOfEntered())
     *
     * @psalm-capabilities read-props
     */
    private function isExitOf(string $exit_id, string $entry_id): bool
    {
        foreach ($this->specializations[$exit_id] ?? [] as $specialization_key => $_) {
            if (isset($this->entries[$entry_id][$specialization_key])
                || isset($this->nodes[$entry_id . TaintFlowGraph::SPECIALIZATION_SEPARATOR . $specialization_key])
            ) {
                return true;
            }
        }

        foreach ($this->entries[$entry_id] ?? [] as $specialization_key => $_) {
            if (isset($this->nodes[$exit_id . TaintFlowGraph::SPECIALIZATION_SEPARATOR . $specialization_key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param self::FREE|self::DESCENDING|string $mode
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function set(string $id, int|string $mode): void
    {
        if ($mode === self::DESCENDING) {
            $this->setDescending($id);
        } elseif ($mode === self::FREE) {
            if (!isset($this->free[$id])) {
                $this->free[$id] = true;
                $this->queue[] = [$id, self::FREE];
            }
        } elseif (!isset($this->balanced[$id][$mode])) {
            if (!array_key_exists($mode, $this->balanced_counts)) {
                $count = 0;
            } elseif ($this->balanced_counts[$mode] === null) {
                return;
            } else {
                $count = $this->balanced_counts[$mode];
            }

            if ($count >= self::MAX_BALANCED) {
                // whatever reaches the exit reaches a sink: so do the entries of all the calls it reaches the exit from
                $this->balanced_counts[$mode] = null;
                $this->setDescending($mode);

                return;
            }

            $this->balanced_counts[$mode] = $count + 1;
            $this->balanced[$id][$mode] = true;
            $this->queue[] = [$id, $mode];
        }
    }

    /**
     * A flow reaching node $id in a call reaches a sink without leaving through a return of the call: so does one
     * reaching it outside of any call
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function setDescending(string $id): void
    {
        if (!isset($this->descending[$id])) {
            $this->descending[$id] = true;
            $this->queue[] = [$id, self::DESCENDING];
        }

        $this->set($id, self::FREE);
    }

    /**
     * Whether the resolution leaves the calls at node $id (see TaintFlowResolution::walk())
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function leavesCalls(string $id): bool
    {
        return $this->leaves_calls[$id] ??= isset($this->forward_edges[$id])
            && (isset($this->shared_state[$id]) || DataFlowNode::isPropertyOrGlobal($id));
    }

    /**
     * The unspecialized id and the specialization key of node $id, if it is specialized
     *
     * @return ?array{string, string}
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function split(string $id): ?array
    {
        $split = $this->splits[$id] ??= $this->splitUncached($id) ?? false;

        return $split === false ? null : $split;
    }

    /**
     * @return ?array{string, string}
     * @psalm-capabilities read-props
     */
    private function splitUncached(string $id): ?array
    {
        $row = $this->nodes[$id] ?? $this->sources[$id] ?? null;

        if ($row !== null) {
            $unspecialized_id = $this->table->getUnspecializedId($id, $row);
            $specialization_key = $this->table->getSpecializationKey($id, $row);

            return $unspecialized_id === null || $specialization_key === null
                ? null
                : [$unspecialized_id, $specialization_key];
        }

        $pos = strpos($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR);

        return $pos === false
            ? null
            : [substr($id, 0, $pos), substr($id, $pos + strlen(TaintFlowGraph::SPECIALIZATION_SEPARATOR))];
    }
}
