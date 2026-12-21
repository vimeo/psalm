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
use function array_values;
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
 * The search follows the closure through the paths of its value. A state of the search is a node and a context: the
 * keys of the arrays and objects the closure is in there, and the specialized calls it entered and didn't leave. Only
 * the nodes between a closure and a callee are searched. They are numbered, as the contexts are, to make states cheap.
 *
 * @internal
 */
final class ClosureCallSearch
{
    /** How many of the innermost keys a closure is under are matched: past them, any key matches */
    private const MAX_KEYS = 3;

    /** How many of the innermost specialized calls a closure is in are matched: past them, any call matches */
    private const MAX_CALLS = 4;

    /**
     * How many contexts a closure has at a node at most: recursive code would otherwise multiply them. Past them, it
     * goes on from the node in ANY_CONTEXT, which may find calls that don't call it but misses none.
     */
    private const MAX_CONTEXTS = 16;

    /** The context any key and any call match in */
    private const ANY_CONTEXT = 0;

    /** The context of a closure in nothing and in no call */
    private const NO_CONTEXT = 1;

    /** What calling the closure gives, in the keys */
    private const RETURNED = '()';

    /** A property of an object with taints of its own, followed by its name, in the keys */
    private const PROPERTY = '->';

    /** What a step does to the context, unless it is a path type that changes the keys. A call follows the first two */
    private const ENTER = 'enter ';
    private const LEAVE = 'leave ';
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

    /** @var list<string> what the steps do to the context */
    private array $effects = [self::NOTHING];

    /** @var list<array{list<string>, list<string>}> the keys and the calls of the contexts, the innermost last */
    private array $contexts = [[[], []], [[], []]];

    /** @var array<string, int> */
    private array $context_ids = ["\1" => self::NO_CONTEXT];

    /** @var array<int, array<int, int>> effect => context => the context after it, -1 if the closure doesn't take it */
    private array $transitions = [];

    /** @var array<int, int> context => the same out of any call */
    private array $contexts_outside = [];

    /** @var array<string, list<array{string, ?string}>> what was found from a state */
    private array $found = [];

    /**
     * @param array<string, array<string, Path>> $edges
     * @param array<string, array<string, string>> $specializations
     * @param array<string, true> $despecialized_calls
     * @param array<string, true> $shared_state
     * @param array<string, mixed> $callees by the ids of the nodes called
     * @param list<string> $closure_ids
     * @psalm-external-mutation-free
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
     * The nodes called that may hold the closure of the node $closure_id, each with the specialized call the closure is
     * in there, or null if it is in none or in calls of which any matches
     *
     * @return list<array{string, ?string}>
     * @psalm-external-mutation-free
     */
    public function find(string $closure_id): array
    {
        if (!isset($this->numbers[$closure_id])) {
            return [];
        }

        $number = $this->numbers[$closure_id];
        $context = self::NO_CONTEXT;
        $passed = [];

        // closures are often given one after the other to the same function-like: what is found past it is the same
        while (!isset($this->callees[$number])
            && !isset($passed[$number])
            && count($this->steps[$number] ?? []) === 1
        ) {
            $passed[$number] = true;
            $context = $this->getContextAfter($context, $this->steps[$number][0]);

            if ($context === -1) {
                return [];
            }

            $number = $this->steps[$number][0] >> 32;
        }

        return $this->found[$number . ' ' . $context] ??= $this->findFrom($number, $context);
    }

    /**
     * @return list<array{string, ?string}>
     * @psalm-external-mutation-free
     */
    private function findFrom(int $number, int $context): array
    {
        /** @var array<int, array<int, true>> $visited the contexts by node */
        $visited = [$number => [$context => true]];
        $queue = [[$number, $context]];

        while (($state = array_pop($queue)) !== null) {
            [$number, $context] = $state;

            if ($context !== self::ANY_CONTEXT && isset($visited[$number][self::ANY_CONTEXT])) {
                continue;
            }

            foreach ($this->steps[$number] ?? [] as $step) {
                $to_context = $this->getContextAfter($context, $step);
                $to_number = $step >> 32;

                if ($to_context === -1
                    || isset($visited[$to_number][$to_context])
                    || isset($visited[$to_number][self::ANY_CONTEXT])
                ) {
                    continue;
                }

                if (count($visited[$to_number] ?? []) >= self::MAX_CONTEXTS) {
                    Perf\Collector::cap('taint.closure_contexts');
                    $to_context = self::ANY_CONTEXT;
                }

                $visited[$to_number][$to_context] = true;
                $queue[] = [$to_number, $to_context];
            }
        }

        $found = [];

        foreach ($this->callees as $number => $callee_id) {
            foreach ($visited[$number] ?? [] as $context => $_) {
                [$keys, $calls] = $this->contexts[$context];

                if ($keys === []) {
                    $call = $calls === [] ? null : $calls[array_key_last($calls)];
                    $found[$callee_id . ' ' . ($call ?? '')] = [$callee_id, $call];
                }
            }
        }

        ksort($found);

        return array_values($found);
    }

    /**
     * The context after the step $step, -1 if the closure doesn't take it
     *
     * @psalm-external-mutation-free
     */
    private function getContextAfter(int $context, int $step): int
    {
        if ($context === self::ANY_CONTEXT) {
            return $context;
        }

        $effect = $step & 0xFFFFFFFF;

        if ($effect !== 0) {
            $context = $this->transitions[$effect][$context] ??= $this->applyEffect($context, $this->effects[$effect]);
        }

        return $context !== -1 && isset($this->shared[$step >> 32])
            ? $this->contexts_outside[$context] ??= $this->getContextId($this->contexts[$context][0], [])
            : $context;
    }

    /** @psalm-external-mutation-free */
    private function applyEffect(int $context, string $effect): int
    {
        [$keys, $calls] = $this->contexts[$context];

        if (str_starts_with($effect, self::ENTER)) {
            return $this->getContextId($keys, [...$calls, substr($effect, strlen(self::ENTER))]);
        }

        if (str_starts_with($effect, self::LEAVE)) {
            if ($calls === []) {
                return $context;
            }

            return $calls[array_key_last($calls)] === substr($effect, strlen(self::LEAVE))
                ? $this->getContextId($keys, array_slice($calls, 0, -1))
                : -1;
        }

        $keys = self::getKeysAfter($keys, $effect);

        return $keys === null ? -1 : $this->getContextId($keys, $calls);
    }

    /**
     * @param list<string> $keys
     * @param list<string> $calls
     * @psalm-external-mutation-free
     */
    private function getContextId(array $keys, array $calls): int
    {
        $keys = array_slice($keys, -self::MAX_KEYS);
        $calls = array_slice($calls, -self::MAX_CALLS);
        $context = implode("\0", $keys) . "\1" . implode("\0", $calls);

        if (!isset($this->context_ids[$context])) {
            $this->context_ids[$context] = count($this->contexts);
            $this->contexts[] = [$keys, $calls];
        }

        return $this->context_ids[$context];
    }

    /**
     * Numbers the nodes the closures reach, whatever the context, that reach a callee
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
     * TaintFlowResolution::walk()), with what that does to the context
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
                substr($id, 0, $separator) => isset($despecialized_calls[$call]) ? self::NOTHING : self::ENTER . $call,
            ];
        }

        foreach ($specializations[$id] ?? [] as $call => $to_id) {
            $steps[$to_id] = isset($despecialized_calls[$call]) ? self::NOTHING : self::LEAVE . $call;
        }

        return $steps;
    }

    /**
     * What a path of type $path_type to the node $to_id does to the context, null if no closure takes it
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
        $outer_keys = array_slice($keys, 0, -1);

        if ($path_type === self::CALL_RESULT) {
            return $innermost === self::RETURNED ? $outer_keys : null;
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

        if ($innermost === null) {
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
