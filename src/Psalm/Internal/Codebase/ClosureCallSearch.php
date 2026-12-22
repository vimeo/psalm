<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\Path;
use Psalm\Internal\Perf;

use function array_any;
use function array_key_last;
use function array_pop;
use function array_slice;
use function count;
use function implode;
use function ksort;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;

/**
 * Finds the calls whose callee may hold a closure, when the analysis of the call doesn't know which one it is: the
 * closure was kept in a property or in an array, or given to or returned by another function-like.
 *
 * The search follows the closure through the paths of its value, with the keys of the arrays and objects it is in. The
 * body of a specialized call is searched once for the keys the closure has there, whichever call it enters it through,
 * and left through the calls it was entered through: each such body is an entry. What is reached out of any call, or
 * through what any call may read, is one too, so that the closures getting there share it.
 *
 * Only the nodes between a closure and a callee are searched. They are numbered, as the lists of keys are.
 *
 * @psalm-capabilities read-props|write-this-props|write-refs
 * @internal
 */
final class ClosureCallSearch
{
    /** How many of the innermost keys a closure is under are matched: past them, any key matches */
    private const MAX_KEYS = 3;

    /**
     * How many lists of keys closures have at a node at most: recursive code would otherwise multiply them. Past them,
     * any key matches, which may find calls that don't call the closure but misses none.
     */
    private const MAX_KEY_LISTS = 32;

    /** Keys not known, at the start of the list: any key matches */
    private const ANY_KEYS = '*';

    /** The numbers of the list of ANY_KEYS alone and of the empty one */
    private const ANY_KEYS_LIST = 0;
    private const NO_KEYS_LIST = 1;

    /** What calling the closure gives, in the keys */
    private const RETURNED = '()';

    /** A property of an object with taints of its own, followed by its name, in the keys */
    private const PROPERTY = '->';

    /** What a step does, unless it is a path type that changes the keys. A specialized call follows the first two. */
    private const ENTER = 'enter ';
    private const LEAVE = 'leave ';

    /** Into the body of a call that isn't told apart from the others, or out of it */
    private const ANY_CALL = 'any call';
    private const CALL_RESULT = 'call result';
    private const NOTHING = '';

    /** @var array<string, int> the numbers of the nodes a closure reaches and that reach a callee */
    private array $numbers = [];

    /** @var array<int, string> the callees, by the numbers of their nodes */
    private array $callees = [];

    /** @var array<int, true> the numbers of the nodes any call may read what another left in */
    private array $shared = [];

    /** @var array<int, list<int>> the number of a node => the steps from it: `$to_number << 32 | $effect` */
    private array $steps = [];

    /** @var list<string> what the steps do */
    private array $effects = [self::NOTHING];

    /** @var list<list<string>> the lists of keys, the innermost last */
    private array $key_lists = [[self::ANY_KEYS], []];

    /** @var array<string, int> */
    private array $key_list_numbers = [self::ANY_KEYS => self::ANY_KEYS_LIST, '' => self::NO_KEYS_LIST];

    /** @var array<int, array<int, int>> effect => list of keys => the one after, -1 if the closure doesn't take it */
    private array $transitions = [];

    /** @var array<int, array<int, true>> node => the lists of keys closures have there */
    private array $key_lists_at = [];

    /** @var array<string, int> */
    private array $entry_numbers = [];

    /** @var list<bool> whether the entry is the body of a specialized call */
    private array $entry_is_call = [];

    /** @var list<array<int, true>> entry => its states: `$node << 32 | $key_list` */
    private array $entry_states = [];

    /** @var list<array<int, array<string, true>>> entry => the ones entered from it, with the calls, '' for any */
    private array $entry_next = [];

    /** @var list<array<string, array<int, true>>> entry => the calls it is entered through, with their own entries */
    private array $entry_callers = [];

    /** @var list<array<string, array<int, true>>> entry => the calls it may be left through, with the states after */
    private array $entry_exits = [];

    /** @var list<array<int, true>> entry => the callees that may hold the closure there */
    private array $entry_callees = [];

    /** @var list<array{int, int}> the states to go on from, with their entries */
    private array $queue = [];

    /**
     * @param array<string, array<string, Path>> $edges
     * @param array<string, array<string, string>> $specializations
     * @param array<string, true> $despecialized_calls
     * @param array<string, true> $shared_state
     * @param array<string, mixed> $callees by the ids of the nodes called
     * @param list<string> $closure_ids
     * @psalm-capabilities read-props
     */
    public function __construct(
        array $edges,
        array $specializations,
        array $despecialized_calls,
        array $shared_state,
        array $callees,
        array $closure_ids,
    ) {
        $this->numberNodesBetween($edges, $specializations, $callees, $closure_ids);

        $effect_ids = [self::NOTHING => 0];

        foreach ($this->numbers as $id => $number) {
            if (isset($callees[$id])) {
                $this->callees[$number] = $id;
            }

            if (isset($shared_state[$id]) || DataFlowNode::isPropertyOrGlobal($id)) {
                $this->shared[$number] = true;
            }

            $steps = self::getSteps($id, $edges, $specializations, $despecialized_calls);
            // the graphs of the forked workers are merged in any order
            ksort($steps);

            foreach ($steps as $to_id => $effect) {
                if (!isset($this->numbers[$to_id])) {
                    continue;
                }

                if (!isset($effect_ids[$effect])) {
                    $effect_ids[$effect] = count($this->effects);
                    $this->effects[] = $effect;
                }

                $this->steps[$number][] = $this->numbers[$to_id] << 32 | $effect_ids[$effect];
            }
        }
    }

    /**
     * The nodes called that may hold the closure of the node $closure_id, each with the specialized call whose body it
     * is called in, or null if it is in none
     *
     * @return list<array{string, ?string}>
     * @psalm-external-mutation-free
     */
    public function find(string $closure_id): array
    {
        if (!isset($this->numbers[$closure_id])) {
            return [];
        }

        $first_entry = $this->getEntry($this->numbers[$closure_id], self::NO_KEYS_LIST, false);
        $this->search();

        $found = [];

        foreach ($this->entry_callees[$first_entry] as $callee => $_) {
            $found[$this->callees[$callee]][''] = true;
        }

        $seen = [$first_entry => true];
        $entries = [$first_entry];

        while (($entry = array_pop($entries)) !== null) {
            foreach ($this->entry_next[$entry] as $next_entry => $calls) {
                foreach ($this->entry_callees[$next_entry] as $callee => $_) {
                    $found[$this->callees[$callee]] = ($found[$this->callees[$callee]] ?? []) + $calls;
                }

                if (!isset($seen[$next_entry])) {
                    $seen[$next_entry] = true;
                    $entries[] = $next_entry;
                }
            }
        }

        ksort($found);
        $called = [];

        foreach ($found as $callee_id => $calls) {
            ksort($calls);

            foreach ($calls as $call => $_) {
                $called[] = [$callee_id, $call === '' ? null : $call];
            }
        }

        return $called;
    }

    /** @psalm-external-mutation-free */
    private function search(): void
    {
        while (($item = array_pop($this->queue)) !== null) {
            [$entry, $state] = $item;
            $node = $state >> 32;
            $key_list = $state & 0xFFFFFFFF;

            if (isset($this->callees[$node])
                && ($key_list === self::ANY_KEYS_LIST || $key_list === self::NO_KEYS_LIST)
            ) {
                $this->entry_callees[$entry][$node] = true;
            }

            foreach ($this->steps[$node] ?? [] as $step) {
                $this->takeStep($entry, $key_list, $step >> 32, $step & 0xFFFFFFFF);
            }
        }
    }

    /** @psalm-external-mutation-free */
    private function takeStep(int $entry, int $key_list, int $to_node, int $effect_number): void
    {
        $effect = $this->effects[$effect_number];

        if (str_starts_with($effect, self::ENTER)) {
            $call = substr($effect, strlen(self::ENTER));
            $body = $this->getEntry($to_node, $key_list, true);
            $this->entry_next[$entry][$body][$call] = true;

            if (!isset($this->entry_callers[$body][$call][$entry])) {
                $this->entry_callers[$body][$call][$entry] = true;

                foreach ($this->entry_exits[$body][$call] ?? [] as $state => $_) {
                    $this->reach($entry, $state >> 32, $state & 0xFFFFFFFF);
                }
            }

            return;
        }

        $leaves = str_starts_with($effect, self::LEAVE);

        if ($leaves && $this->entry_is_call[$entry]) {
            $call = substr($effect, strlen(self::LEAVE));
            $this->entry_exits[$entry][$call][$to_node << 32 | $key_list] = true;

            foreach ($this->entry_callers[$entry][$call] ?? [] as $caller => $_) {
                $this->reach($caller, $to_node, $key_list);
            }

            return;
        }

        if (!$leaves && $effect !== self::ANY_CALL && $effect !== self::NOTHING) {
            $key_list = $this->transitions[$effect_number][$key_list]
                ??= $this->getKeyListAfter($this->key_lists[$key_list], $effect);

            if ($key_list === -1) {
                return;
            }
        }

        if (isset($this->shared[$to_node])
            || (!$this->entry_is_call[$entry] && ($leaves || $effect === self::ANY_CALL))
        ) {
            $this->entry_next[$entry][$this->getEntry($to_node, $key_list, false)][''] = true;
        } else {
            $this->reach($entry, $to_node, $key_list);
        }
    }

    /**
     * The entry starting at the node $node with the keys $key_list, in the body of a specialized call or out of any
     *
     * @psalm-external-mutation-free
     */
    private function getEntry(int $node, int $key_list, bool $is_call): int
    {
        $key_list = $this->limitKeyLists($node, $key_list);
        $key = $node . ' ' . $key_list . ($is_call ? ' call' : '');

        if (!isset($this->entry_numbers[$key])) {
            $entry = count($this->entry_states);
            $this->entry_numbers[$key] = $entry;
            $this->entry_is_call[] = $is_call;
            $this->entry_states[] = [];
            $this->entry_next[] = [];
            $this->entry_callers[] = [];
            $this->entry_exits[] = [];
            $this->entry_callees[] = [];
            $this->reach($entry, $node, $key_list);
        }

        return $this->entry_numbers[$key];
    }

    /** @psalm-external-mutation-free */
    private function reach(int $entry, int $node, int $key_list): void
    {
        $key_list = $this->limitKeyLists($node, $key_list);
        $state = $node << 32 | $key_list;

        if (!isset($this->entry_states[$entry][$state])
            && !isset($this->entry_states[$entry][$node << 32 | self::ANY_KEYS_LIST])
        ) {
            $this->entry_states[$entry][$state] = true;
            $this->queue[] = [$entry, $state];
        }
    }

    /** @psalm-external-mutation-free */
    private function limitKeyLists(int $node, int $key_list): int
    {
        if ($key_list === self::ANY_KEYS_LIST || isset($this->key_lists_at[$node][$key_list])) {
            return $key_list;
        }

        if (count($this->key_lists_at[$node] ?? []) >= self::MAX_KEY_LISTS) {
            Perf\Collector::cap('taint.closure_key_lists');

            return self::ANY_KEYS_LIST;
        }

        $this->key_lists_at[$node][$key_list] = true;

        return $key_list;
    }

    /**
     * @param list<string> $keys
     * @return int -1 if a value under $keys doesn't take the path
     * @psalm-external-mutation-free
     */
    private function getKeyListAfter(array $keys, string $path_type): int
    {
        $keys = self::getKeysAfter($keys, $path_type);

        if ($keys === null) {
            return -1;
        }

        if (count($keys) > self::MAX_KEYS) {
            $keys = [self::ANY_KEYS, ...array_slice($keys, -self::MAX_KEYS)];
        }

        $key = implode("\0", $keys);

        if (!isset($this->key_list_numbers[$key])) {
            $this->key_list_numbers[$key] = count($this->key_lists);
            $this->key_lists[] = $keys;
        }

        return $this->key_list_numbers[$key];
    }

    /**
     * Numbers the nodes the closures reach, whatever their keys, that reach a callee
     *
     * @param array<string, array<string, Path>> $edges
     * @param array<string, array<string, string>> $specializations
     * @param array<string, mixed> $callees
     * @param list<string> $closure_ids
     * @psalm-external-mutation-free
     */
    private function numberNodesBetween(
        array $edges,
        array $specializations,
        array $callees,
        array $closure_ids,
    ): void {
        /** @var array<string, int> $reached */
        $reached = [];
        $ids = [];
        // whether what is returned by a closure reaches the node: only that goes on through the result of a call
        $returned = [];
        $queue = [];
        // The nodes a node is reached from, as linked lists: an array for each of them would take hundreds of MB.
        // Node => its last origin; origin => its node, the origin before it
        $last_origins = [];
        $origin_nodes = [-1];
        $previous_origins = [0];

        foreach ($closure_ids as $closure_id) {
            $reached[$closure_id] = count($ids);
            $queue[] = count($ids);
            $ids[] = $closure_id;
            $returned[] = false;
            $last_origins[] = 0;
        }

        while (($node = array_pop($queue)) !== null) {
            foreach (self::getSteps($ids[$node], $edges, $specializations, []) as $to_id => $effect) {
                if ($effect === self::CALL_RESULT && !$returned[$node]) {
                    continue;
                }

                $is_returned = $returned[$node] || $effect === 'closure';
                $to_node = $reached[$to_id] ?? null;

                if ($to_node === null) {
                    $to_node = $reached[$to_id] = count($ids);
                    $queue[] = $to_node;
                    $ids[] = $to_id;
                    $returned[] = $is_returned;
                    $last_origins[] = 0;
                } elseif ($is_returned && !$returned[$to_node]) {
                    $returned[$to_node] = true;
                    $queue[] = $to_node;
                }

                $previous_origins[] = $last_origins[$to_node];
                $last_origins[$to_node] = count($origin_nodes);
                $origin_nodes[] = $node;
            }
        }

        foreach ($callees as $callee_id => $_) {
            if (isset($reached[$callee_id])) {
                $this->numbers[$callee_id] = count($this->numbers);
                $queue[] = $reached[$callee_id];
            }
        }

        while (($node = array_pop($queue)) !== null) {
            for ($origin = $last_origins[$node]; $origin !== 0; $origin = $previous_origins[$origin]) {
                $from_node = $origin_nodes[$origin];

                if (!isset($this->numbers[$ids[$from_node]])) {
                    $this->numbers[$ids[$from_node]] = count($this->numbers);
                    $queue[] = $from_node;
                }
            }
        }
    }

    /**
     * The nodes the value of the node $id goes on to, as the resolution goes on from it (see
     * TaintFlowResolution::walk()), with what that does to it
     *
     * @param array<string, array<string, Path>> $edges
     * @param array<string, array<string, string>> $specializations
     * @param array<string, true> $despecialized_calls
     * @return array<string, string>
     * @psalm-pure
     */
    private static function getSteps(
        string $id,
        array $edges,
        array $specializations,
        array $despecialized_calls,
    ): array {
        $steps = [];

        if (isset($edges[$id])) {
            foreach ($edges[$id] as $to_id => $path) {
                $effect = self::getEffect($path->type, $to_id);

                if ($effect !== null) {
                    $steps[$to_id] = $effect;
                }
            }

            return $steps;
        }

        $separator = strpos($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR);

        if ($separator !== false) {
            $call = substr($id, $separator + strlen(TaintFlowGraph::SPECIALIZATION_SEPARATOR));

            // the calls of an impure function-like share its body: it is left through any of them
            return [
                substr($id, 0, $separator) => isset($despecialized_calls[$call]) ? self::ANY_CALL : self::ENTER . $call,
            ];
        }

        foreach ($specializations[$id] ?? [] as $call => $to_id) {
            $steps[$to_id] = isset($despecialized_calls[$call]) ? self::ANY_CALL : self::LEAVE . $call;
        }

        return $steps;
    }

    /**
     * What a path of type $path_type to the node $to_id does, null if no closure takes it
     *
     * @psalm-pure
     */
    private static function getEffect(string $path_type, string $to_id): ?string
    {
        if ($path_type === 'closure') {
            return $path_type;
        }

        // what the call of a closure gives (see FunctionCallAnalyzer::taintCallOfUnknownCallable())
        if (str_starts_with($to_id, DataFlowNode::CLOSURE_RESULT . ' from ')) {
            return self::CALL_RESULT;
        }

        if (str_starts_with($path_type, 'arrayvalue-')
            || str_starts_with($path_type, 'property-assignment-')
            || str_starts_with($path_type, 'property-fetch')
        ) {
            return $path_type;
        }

        // the keys of an array hold no closure, nor does a string made of a value
        return str_starts_with($path_type, 'arraykey-')
            || $path_type === DataFlowGraph::SERIALIZATION_PATH_TYPE
            || $path_type === DataFlowGraph::UNSERIALIZATION_PATH_TYPE
            || $path_type === DataFlowGraph::TEXT_UNSERIALIZATION_PATH_TYPE
                ? null
                : self::NOTHING;
    }

    /**
     * The keys of what a value under $keys is in after a path, null if it doesn't take the path
     *
     * @param list<string> $keys the innermost last
     * @return list<string>|null
     * @psalm-pure
     */
    private static function getKeysAfter(array $keys, string $path_type): ?array
    {
        if ($path_type === 'closure') {
            return [...$keys, self::RETURNED];
        }

        $innermost = $keys === [] ? null : $keys[array_key_last($keys)];
        // what is under keys not known may be under any others
        $outer_keys = $innermost === self::ANY_KEYS ? $keys : array_slice($keys, 0, -1);

        if ($path_type === self::CALL_RESULT) {
            return $innermost === self::RETURNED || $innermost === self::ANY_KEYS ? $outer_keys : null;
        }

        if (str_starts_with($path_type, 'property-assignment-')) {
            return [...$keys, self::PROPERTY . substr($path_type, strlen('property-assignment-'))];
        }

        $is_in_array = $innermost !== null
            && $innermost !== self::RETURNED
            && !str_starts_with($innermost, self::PROPERTY);

        if (str_starts_with($path_type, 'property-fetch')) {
            if ($innermost === null || !str_starts_with($innermost, self::PROPERTY)) {
                return $keys;
            }

            $fetched_key = substr($path_type, strlen('property-fetch-'));

            return $fetched_key === '' || $innermost === self::PROPERTY . $fetched_key ? $outer_keys : null;
        }

        if (str_starts_with($path_type, 'arrayvalue-overwrite-')) {
            return $innermost === substr($path_type, strlen('arrayvalue-overwrite')) ? null : $keys;
        }

        if (str_starts_with($path_type, 'arrayvalue-assignment')) {
            return [...$keys, self::getArrayKey(substr($path_type, strlen('arrayvalue-assignment')))];
        }

        if ($innermost === null || $innermost === self::ANY_KEYS) {
            return $keys;
        }

        $fetched_key = self::getArrayKey(substr($path_type, strlen('arrayvalue-fetch')));

        if (!$is_in_array) {
            return null;
        }

        return $innermost === '-'
            || $fetched_key === '-'
            || array_any(
                TaintFlowResolution::getFetchedKeys(substr($fetched_key, 1)),
                static fn(string $key): bool => DataFlowGraph::keysMayBeEqual(substr($innermost, 1), $key),
            )
                ? $outer_keys
                : null;
    }

    /**
     * The key of a path of an array value, a bare '-' if it isn't known, as in a foreach loop ('@' and its marker)
     *
     * @psalm-pure
     */
    private static function getArrayKey(string $key): string
    {
        return str_starts_with($key, '-') ? $key : '-';
    }
}
