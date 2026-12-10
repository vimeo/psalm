<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use function array_pop;
use function count;
use function ksort;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;

use const PHP_INT_SIZE;

/**
 * The search of TaintFlowGraph::linkGeneratorSends() for the generator function-likes whose generators what is sent
 * to a generator can be sent to, for many sends at once.
 *
 * It goes backwards from the parent nodes of the generators, matching the calls it leaves through their arguments
 * with the ones it entered through their returns: its states are a node and the stack of the calls entered. Each
 * state has the mask of the sends whose search reaches it, and the search goes on from a state for the sends it
 * didn't have yet. Searched in topological order (see rankStates()), the states many sends reach get all of them
 * before the search goes on from them, so that a region they share is searched once.
 *
 * It stops at the return nodes of generator function-likes, and links the sends of their mask to what their
 * generators receive. A link gives a node already searched a new predecessor: the search goes on from it, for the
 * sends that reached that node, matching any call. A link a send makes can so be found by the search of any send,
 * whatever their order.
 *
 * @internal
 */
final class GeneratorSendSearch
{
    /** How many sends a run() searches for at once: one bit of a mask each */
    public const SENDS_PER_SEARCH = PHP_INT_SIZE * 8;

    /**
     * How many nested calls the search matches: recursive calls nest without end. Deeper, any call matches.
     */
    private const CALL_DEPTH = 8;

    /**
     * Max distinct call stacks per node and send. Past it, any call matches there for that send: paths through shared
     * functions otherwise multiply the stacks without bound.
     */
    private const STACKS = 16;

    /** How many bits the count of the stacks per node and send has (see countStacks()) */
    private const STACK_COUNT_BITS = 4;

    /** @var array<string, array{string, ?string}> node id => its unspecialized id and its specialization key */
    private array $split = [];

    /**
     * Node id => its origins in $reverse that are in $reaching, in the same order
     *
     * @var array<string, list<string>>
     */
    private array $origin_ids = [];

    /**
     * Node id => for each of its origins, the specialization key of the call whose body the search leaves through its
     * arguments there, or null
     *
     * @var array<string, list<?string>>
     */
    private array $origin_calls = [];

    /**
     * The call stacks entered through their returns, interned. Stack id => the specialization key of the call entered
     * last, the stack without it, its number of calls. 0 is the empty stack: any call matches.
     *
     * @var list<string>
     */
    private array $stack_keys = [''];

    /** @var list<int> */
    private array $stack_parents = [0];

    /** @var list<int> */
    private array $stack_depths = [0];

    /** @var array<int, array<string, int>> stack id => specialization key => the stack with that call entered last */
    private array $stack_children = [];

    /** @var array<string, array<int, int>> node id => stack id => state id */
    private array $states = [];

    /** @var list<string> state id => node id */
    private array $state_nodes = [];

    /** @var list<int> state id => stack id */
    private array $state_stacks = [];

    /** @var list<int> state id => mask of the sends whose search reaches it */
    private array $masks = [];

    /**
     * Node id => the bits of the number of states there each send reached, one mask per bit, once the node has
     * STACKS states (see countStacks())
     *
     * @var array<string, list<int>>
     */
    private array $stack_counts = [];

    /** @var array<string, int> node id => mask of the sends that reached STACKS states there */
    private array $full_nodes = [];

    /** @var array<int, int> state id => its rank in the order of the search (see rankStates()) */
    private array $ranks = [];

    /** @var int the rank of the state the search goes on from, given to the states it finds that have none */
    private int $rank = 0;

    /** @var array<int, list<int>> rank => the states to search from */
    private array $queue = [];

    /** @var int the lowest rank $queue may have states of */
    private int $queue_rank = 0;

    /** @var array<int, int> state id => mask of the sends that reached it since it was last searched from */
    private array $pending = [];

    /** @var list<string> bit => the node of what is sent */
    private array $send_ids = [];

    /** @var array<string, int> node of what generators receive (or its specialization) => mask of the sends linked */
    private array $linked = [];

    /** @var list<array{string, string, ?string}> */
    private array $links = [];

    /**
     * @param array<string, array<string, true>> $reverse see TaintFlowGraph::getReverseEdges()
     * @param array<string, true> $reaching see TaintFlowGraph::getNodesReachingGeneratorSentNodes()
     * @param array<string, string> $received_ids the return node id of each generator function-like => the id of the
     *                                            node of what its generators receive
     */
    public function __construct(
        private array $reverse,
        private readonly array $reaching,
        private readonly array $received_ids,
    ) {
    }

    /**
     * Searches for the sends $sends, at most SENDS_PER_SEARCH. Links of earlier runs are kept.
     *
     * @param array<string, array<string, true>> $sends the node of what is sent => the parent nodes of the generator
     * @return list<array{string, string, ?string}> the links to make, in order: the node of what is sent, the return
     *                                              node of the generator function-like, and the specialization of it
     *                                              that is sent to, or null
     */
    public function run(array $sends): array
    {
        $this->states = [];
        $this->state_nodes = [];
        $this->state_stacks = [];
        $this->masks = [];
        $this->stack_counts = [];
        $this->full_nodes = [];
        $this->ranks = [];
        $this->rank = 0;
        $this->send_ids = [];
        $this->linked = [];
        $this->links = [];

        // generator node id => mask
        $seeds = [];
        $bit = 1;

        foreach ($sends as $send_id => $generator_ids) {
            $this->send_ids[] = $send_id;
            ksort($generator_ids);

            foreach ($generator_ids as $generator_id => $_) {
                if (isset($this->reaching[$generator_id])) {
                    $seeds[$generator_id] = ($seeds[$generator_id] ?? 0) | $bit;
                }
            }

            $bit <<= 1;
        }

        if (count($sends) > 1) {
            $this->rankStates($seeds);
        }

        foreach ($seeds as $generator_id => $mask) {
            $this->reach($generator_id, 0, $mask);
        }

        while (($state = $this->popQueue()) !== null) {
            $mask = $this->pending[$state];
            unset($this->pending[$state]);
            $this->rank = $this->ranks[$state] ?? $this->rank;

            $id = $this->state_nodes[$state];
            $stack = $this->state_stacks[$state];

            // a link may change the origins of a node while the search goes on from it
            $from_ids = $this->getOrigins($id);
            $from_stacks = [];

            foreach ($from_ids as $i => $from_id) {
                $from_stacks[] = $this->getOriginStack($id, $stack, $i);
            }

            foreach ($from_ids as $i => $from_id) {
                if ($from_stacks[$i] !== null) {
                    $this->reach($from_id, $from_stacks[$i], $mask);
                }
            }
        }

        $this->ranks = [];

        return $this->links;
    }

    /**
     * Ranks the states the search can reach from $seeds in a topological order of their strongly connected
     * components (Tarjan's algorithm): what reaches a state comes first. As if all the sends were one, the cap on the
     * stacks per node is that of a single send; the search finds the other states by itself, after the state they
     * are reached from.
     *
     * @param array<string, int> $seeds
     */
    private function rankStates(array $seeds): void
    {
        // state id => index in the order the depth-first search finds them
        $index = [];
        $low = [];
        $on_stack = [];
        $stack = [];
        // state id => component, in the order they are completed: the ones a component reaches first
        $components = [];
        $component_count = 0;

        foreach ($seeds as $generator_id => $_) {
            $seed = $this->getState($generator_id, 0);

            if (isset($index[$seed])) {
                continue;
            }

            $index[$seed] = $low[$seed] = count($index);
            $stack[] = $seed;
            $on_stack[$seed] = true;
            // the path of the depth-first search, and the next origin to search from at each state of it
            $path = [$seed];
            $positions = [0];

            while ($path) {
                $top = count($path) - 1;
                $state = $path[$top];
                $position = $positions[$top];
                $id = $this->state_nodes[$state];

                if ($position < count($this->getOrigins($id))) {
                    $positions[$top] = $position + 1;
                    $from_stack = $this->getOriginStack($id, $this->state_stacks[$state], $position);

                    if ($from_stack === null) {
                        continue;
                    }

                    $from_id = $this->origin_ids[$id][$position];

                    if (!isset($this->states[$from_id][$from_stack])
                        && count($this->states[$from_id] ?? []) >= self::STACKS
                    ) {
                        $from_stack = 0;
                    }

                    $successor = $this->getState($from_id, $from_stack);

                    if (!isset($index[$successor])) {
                        $index[$successor] = $low[$successor] = count($index);
                        $stack[] = $successor;
                        $on_stack[$successor] = true;
                        $path[] = $successor;
                        $positions[] = 0;
                    } elseif (isset($on_stack[$successor]) && $index[$successor] < $low[$state]) {
                        $low[$state] = $index[$successor];
                    }

                    continue;
                }

                array_pop($path);
                array_pop($positions);

                if ($low[$state] === $index[$state]) {
                    do {
                        $member = array_pop($stack);
                        unset($on_stack[$member]);
                        $components[$member] = $component_count;
                    } while ($member !== $state);

                    $component_count++;
                }

                if ($path) {
                    $parent = $path[count($path) - 1];

                    if ($low[$state] < $low[$parent]) {
                        $low[$parent] = $low[$state];
                    }
                }
            }
        }

        foreach ($components as $state => $component) {
            $this->ranks[$state] = $component_count - 1 - $component;
        }
    }

    /**
     * Gives the sends $mask to the state of the node $id with the stack $stack, and queues the search from it for
     * those it didn't have. A send that reached STACKS other states at the node gets the empty stack instead.
     */
    private function reach(string $id, int $stack, int $mask): void
    {
        $state = $this->states[$id][$stack] ?? null;

        if ($state !== null) {
            $mask &= ~$this->masks[$state];

            if ($mask === 0) {
                return;
            }
        }

        if ($stack !== 0 && isset($this->full_nodes[$id])) {
            $full = $mask & $this->full_nodes[$id];

            if ($full !== 0) {
                // a new call stack at a node with too many: any call matches
                $this->reach($id, 0, $full);
                $mask &= ~$full;

                if ($mask === 0) {
                    return;
                }
            }
        }

        $state ??= $this->getState($id, $stack);
        $this->masks[$state] |= $mask;
        $this->countStacks($id, $mask);

        if (count($this->getOrigins($id)) === 0) {
            $this->link($state, $mask);

            return;
        }

        if (isset($this->pending[$state])) {
            $this->pending[$state] |= $mask;

            return;
        }

        $this->pending[$state] = $mask;
        $rank = $this->ranks[$state] ?? $this->rank;
        $this->queue[$rank][] = $state;

        if ($rank < $this->queue_rank) {
            $this->queue_rank = $rank;
        }
    }

    private function popQueue(): ?int
    {
        while ($this->queue) {
            if (isset($this->queue[$this->queue_rank])) {
                $state = array_pop($this->queue[$this->queue_rank]);

                if (!$this->queue[$this->queue_rank]) {
                    unset($this->queue[$this->queue_rank]);
                }

                return $state;
            }

            $this->queue_rank++;
        }

        $this->queue_rank = 0;

        return null;
    }

    /**
     * Counts a new state at the node $id for each send of $mask, and records the sends that reach STACKS there.
     *
     * The counts are only kept from the STACKS-th state of the node on: before, no send can have reached that many
     * there. They are kept in STACK_COUNT_BITS masks, the n-th one having the n-th bit of the count of each send.
     */
    private function countStacks(string $id, int $mask): void
    {
        if (!isset($this->stack_counts[$id])) {
            if (count($this->states[$id]) < self::STACKS) {
                return;
            }

            // all the states of the node, with $mask
            $this->stack_counts[$id] = [0, 0, 0, 0];
            $this->full_nodes[$id] = 0;

            foreach ($this->states[$id] as $state) {
                $this->countStacks($id, $this->masks[$state]);
            }

            return;
        }

        $carry = $mask & ~$this->full_nodes[$id];
        $counts = $this->stack_counts[$id];

        for ($bit = 0; $carry !== 0 && $bit < self::STACK_COUNT_BITS; $bit++) {
            $overflow = $counts[$bit] & $carry;
            $counts[$bit] ^= $carry;
            $carry = $overflow;
        }

        $this->stack_counts[$id] = $counts;
        // the count of these sends went past 2 ** STACK_COUNT_BITS - 1: STACKS
        $this->full_nodes[$id] |= $carry;
    }

    /**
     * Links the sends $mask to what the generators of the function-like with the return node of $state receive, if
     * it is one, in the specialization of that node.
     */
    private function link(int $state, int $mask): void
    {
        [$unspecialized_id, $specialization_key] = $this->split[$this->state_nodes[$state]];

        if (!isset($this->received_ids[$unspecialized_id])) {
            return;
        }

        $received_id = $this->received_ids[$unspecialized_id];
        $target_id = $specialization_key === null
            ? $received_id
            : $received_id . TaintFlowGraph::SPECIALIZATION_SEPARATOR . $specialization_key;

        $mask &= ~($this->linked[$target_id] ?? 0);

        if ($mask === 0) {
            return;
        }

        $this->linked[$target_id] = ($this->linked[$target_id] ?? 0) | $mask;

        // [node id, new predecessor]
        $new_predecessors = [];

        if ($specialization_key !== null && !isset($this->reverse[$received_id][$target_id])) {
            $this->reverse[$received_id][$target_id] = true;
            $this->reverse[$target_id][$received_id] = true;
            $new_predecessors[] = [$received_id, $target_id];
        }

        foreach ($this->send_ids as $bit => $send_id) {
            if (($mask >> $bit & 1) === 0) {
                continue;
            }

            $this->links[] = [$send_id, $unspecialized_id, $specialization_key];

            if (!isset($this->reverse[$target_id][$send_id])) {
                $this->reverse[$target_id][$send_id] = true;
                $new_predecessors[] = [$target_id, $send_id];
            }
        }

        // the only nodes whose origins a link changes
        unset(
            $this->origin_ids[$received_id],
            $this->origin_calls[$received_id],
            $this->origin_ids[$target_id],
            $this->origin_calls[$target_id],
        );

        foreach ($new_predecessors as [$linked_id, $from_id]) {
            // reached from $linked_id with any of its call stacks: any call matches
            $reached_by = 0;

            foreach ($this->states[$linked_id] ?? [] as $linked_state) {
                $reached_by |= $this->masks[$linked_state];
            }

            if ($reached_by !== 0) {
                $this->reach($from_id, 0, $reached_by);
            }
        }
    }

    /**
     * The origins of the node $id in $reverse that the search goes on to: none from the return node of a generator
     * function-like
     *
     * @return list<string>
     */
    private function getOrigins(string $id): array
    {
        if (isset($this->origin_ids[$id])) {
            return $this->origin_ids[$id];
        }

        [$unspecialized_id, $specialization_key] = $this->split[$id] ??= self::split($id);

        $origin_ids = [];
        $origin_calls = [];

        if (!isset($this->received_ids[$unspecialized_id])) {
            $call_prefix = $specialization_key === null ? $id . TaintFlowGraph::SPECIALIZATION_SEPARATOR : null;

            foreach ($this->reverse[$id] ?? [] as $from_id => $_) {
                if (!isset($this->reaching[$from_id])) {
                    // a specialization linked during the search isn't in $reaching
                    $separator = strpos($from_id, TaintFlowGraph::SPECIALIZATION_SEPARATOR);

                    if ($separator === false || !isset($this->reaching[substr($from_id, 0, $separator)])) {
                        continue;
                    }
                }

                $origin_ids[] = $from_id;
                $origin_calls[] = $call_prefix !== null && str_starts_with($from_id, $call_prefix)
                    ? substr($from_id, strlen($call_prefix))
                    : null;
            }
        }

        $this->origin_ids[$id] = $origin_ids;
        $this->origin_calls[$id] = $origin_calls;

        return $origin_ids;
    }

    /**
     * The stack the search goes on with from the node $id with the stack $stack through its origin $i, or null if it
     * leaves a body through the arguments of a call other than the one it entered
     */
    private function getOriginStack(string $id, int $stack, int $i): ?int
    {
        [$unspecialized_id, $specialization_key] = $this->split[$id];

        if ($specialization_key !== null && $this->origin_ids[$id][$i] === $unspecialized_id) {
            // into the body of a call through its return
            if ($this->stack_depths[$stack] >= self::CALL_DEPTH) {
                // too deep (recursion): any call matches
                return 0;
            }

            if (!isset($this->stack_children[$stack][$specialization_key])) {
                $this->stack_children[$stack][$specialization_key] = count($this->stack_keys);
                $this->stack_keys[] = $specialization_key;
                $this->stack_parents[] = $stack;
                $this->stack_depths[] = $this->stack_depths[$stack] + 1;
            }

            return $this->stack_children[$stack][$specialization_key];
        }

        if ($stack === 0 || $this->origin_calls[$id][$i] === null) {
            return $stack;
        }

        // out of a body through the arguments of a call: the one entered
        return $this->stack_keys[$stack] === $this->origin_calls[$id][$i] ? $this->stack_parents[$stack] : null;
    }

    private function getState(string $id, int $stack): int
    {
        if (isset($this->states[$id][$stack])) {
            return $this->states[$id][$stack];
        }

        $state = count($this->state_nodes);
        $this->states[$id][$stack] = $state;
        $this->state_nodes[] = $id;
        $this->state_stacks[] = $stack;
        $this->masks[] = 0;

        return $state;
    }

    /**
     * The unspecialized id and the specialization key of the node $id, or $id and null if it is not specialized
     *
     * @return array{string, ?string}
     * @psalm-pure
     */
    private static function split(string $id): array
    {
        $separator = strpos($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR);

        if ($separator === false) {
            return [$id, null];
        }

        return [
            substr($id, 0, $separator),
            substr($id, $separator + strlen(TaintFlowGraph::SPECIALIZATION_SEPARATOR)),
        ];
    }
}
