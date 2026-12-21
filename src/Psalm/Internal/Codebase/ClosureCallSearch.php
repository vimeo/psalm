<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\Path;

use function array_key_last;
use function array_keys;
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
 * The search follows the closure through the paths of its value, matching the keys of the arrays and objects it is in
 * and the specialized calls it enters. Only the nodes between a closure and a callee are searched.
 *
 * @internal
 */
final class ClosureCallSearch
{
    /** How many of the innermost keys a closure is under are matched: past them, any key matches */
    private const MAX_KEYS = 3;

    /** How many of the innermost specialized calls a closure is in are matched: past them, any call matches */
    private const MAX_CALLS = 4;

    /** Recursive code would otherwise multiply the keys and calls of the nodes of a closure */
    private const MAX_STATES = 10_000;

    /** What calling the closure gives, in the keys */
    private const RETURNED = '()';

    /** A property of an object with taints of its own, followed by its name, in the keys */
    private const PROPERTY = '->';

    /** @var array<string, true> the nodes a closure reaches and that reach a callee */
    private array $between = [];

    /**
     * @param array<string, array<string, Path>> $edges
     * @param array<string, array<string, string>> $specializations
     * @param array<string, true> $despecialized_calls
     * @param array<string, mixed> $callees by the ids of the nodes called
     * @param list<string> $closure_ids
     * @psalm-external-mutation-free
     */
    public function __construct(
        private readonly array $edges,
        private readonly array $specializations,
        private readonly array $despecialized_calls,
        private readonly array $callees,
        array $closure_ids,
    ) {
        $origins = $this->getOrigins($closure_ids);
        $queue = [];

        foreach ($callees as $callee_id => $_) {
            if (isset($origins[$callee_id])) {
                $this->between[$callee_id] = true;
                $queue[] = $callee_id;
            }
        }

        while (($id = array_pop($queue)) !== null) {
            foreach ($origins[$id] as $from_id) {
                if (!isset($this->between[$from_id])) {
                    $this->between[$from_id] = true;
                    $queue[] = $from_id;
                }
            }
        }
    }

    /**
     * The nodes of $callees that may hold the closure of the node $closure_id
     *
     * @return list<string>
     * @psalm-mutation-free
     */
    public function find(string $closure_id): array
    {
        if (!isset($this->between[$closure_id])) {
            return [];
        }

        $found = [];
        $visited = [];
        /** @var list<array{string, list<string>, list<string>}> $queue the node, the keys and the calls */
        $queue = [[$closure_id, [], []]];

        while (($state = array_pop($queue)) !== null && count($visited) < self::MAX_STATES) {
            [$id, $keys, $calls] = $state;

            if ($keys === [] && isset($this->callees[$id])) {
                $found[$id] = true;
            }

            foreach ($this->getNext($id, $keys, $calls) as $next) {
                [$to_id, $to_keys, $to_calls] = $next;
                $key = $to_id . "\1" . implode("\0", $to_keys) . "\1" . implode("\0", $to_calls);

                if (isset($this->between[$to_id]) && !isset($visited[$key])) {
                    $visited[$key] = true;
                    $queue[] = $next;
                }
            }
        }

        ksort($found);

        return array_keys($found);
    }

    /**
     * @param list<string> $keys
     * @param list<string> $calls
     * @return list<array{string, list<string>, list<string>}>
     * @psalm-mutation-free
     */
    private function getNext(string $id, array $keys, array $calls): array
    {
        $next = [];

        if (isset($this->edges[$id])) {
            foreach ($this->edges[$id] as $to_id => $path) {
                $to_keys = self::getKeysAfter($keys, $path->type, $to_id);

                if ($to_keys !== null) {
                    $next[] = [$to_id, array_slice($to_keys, -self::MAX_KEYS), $calls];
                }
            }

            return $next;
        }

        $entered = self::splitSpecialization($id);

        if ($entered !== null) {
            [$to_id, $call] = $entered;

            // the calls of an impure function-like share its body: it is left through any of them
            if (!isset($this->despecialized_calls[$call])) {
                $calls = array_slice([...$calls, $call], -self::MAX_CALLS);
            }

            return [[$to_id, $keys, $calls]];
        }

        $entered_call = $calls === [] ? null : $calls[array_key_last($calls)];

        foreach ($this->specializations[$id] ?? [] as $call => $to_id) {
            if ($entered_call === null || isset($this->despecialized_calls[$call])) {
                $next[] = [$to_id, $keys, $calls];
            } elseif ($entered_call === $call) {
                $next[] = [$to_id, $keys, array_slice($calls, 0, -1)];
            }
        }

        return $next;
    }

    /**
     * The nodes the closures reach, whatever the keys and the calls, with the nodes they are reached from
     *
     * @param list<string> $closure_ids
     * @return array<string, list<string>>
     * @psalm-mutation-free
     */
    private function getOrigins(array $closure_ids): array
    {
        $origins = [];
        // whether what is returned by a closure reaches the node: only that goes on through the result of a call
        $returned = [];
        $queue = [];

        foreach ($closure_ids as $closure_id) {
            $origins[$closure_id] = [];
            $returned[$closure_id] = false;
            $queue[] = $closure_id;
        }

        while (($id = array_pop($queue)) !== null) {
            $next = [];

            foreach ($this->edges[$id] ?? [] as $to_id => $path) {
                if ($path->type === 'closure') {
                    $next[$to_id] = true;
                } elseif ($returned[$id] || !self::isCallResult($to_id)) {
                    $next[$to_id] = $returned[$id];
                }
            }

            if (!isset($this->edges[$id])) {
                $entered = self::splitSpecialization($id);

                foreach ($entered === null ? $this->specializations[$id] ?? [] : [$entered[0]] as $to_id) {
                    $next[$to_id] = $returned[$id];
                }
            }

            foreach ($next as $to_id => $is_returned) {
                if (!isset($returned[$to_id])) {
                    $returned[$to_id] = $is_returned;
                    $queue[] = $to_id;
                } elseif ($is_returned && !$returned[$to_id]) {
                    $returned[$to_id] = true;
                    $queue[] = $to_id;
                }

                $origins[$to_id][] = $id;
            }
        }

        return $origins;
    }

    /**
     * The keys of what a value under $keys is in after a path to the node $to_id, null if it doesn't take the path
     *
     * @param list<string> $keys the innermost last
     * @return list<string>|null
     * @psalm-pure
     */
    private static function getKeysAfter(array $keys, string $path_type, string $to_id): ?array
    {
        if ($path_type === 'closure') {
            return [...$keys, self::RETURNED];
        }

        $innermost = $keys === [] ? null : $keys[array_key_last($keys)];

        if (self::isCallResult($to_id)) {
            return $innermost === self::RETURNED ? array_slice($keys, 0, -1) : null;
        }

        if (str_starts_with($path_type, 'arraykey-')) {
            return null;
        }

        if (str_starts_with($path_type, 'arrayvalue-assignment')) {
            return [...$keys, substr($path_type, strlen('arrayvalue-assignment'))];
        }

        if (str_starts_with($path_type, 'property-assignment-')) {
            return [...$keys, self::PROPERTY . substr($path_type, strlen('property-assignment-'))];
        }

        if (str_starts_with($path_type, 'arrayvalue-fetch')) {
            $fetched = substr($path_type, strlen('arrayvalue-fetch'));
            $is_fetched = $innermost === null
                || $innermost === ''
                || $innermost === $fetched
                || ($fetched === '' && $innermost[0] === '-' && !str_starts_with($innermost, self::PROPERTY));

            return $is_fetched ? array_slice($keys, 0, -1) : null;
        }

        if (str_starts_with($path_type, 'property-fetch')) {
            if ($innermost === null || !str_starts_with($innermost, self::PROPERTY)) {
                return $keys;
            }

            $fetched = substr($path_type, strlen('property-fetch-'));

            return $fetched === '' || $innermost === self::PROPERTY . $fetched ? array_slice($keys, 0, -1) : null;
        }

        return $keys;
    }

    /**
     * Whether the node is of what the call of a closure gives (see FunctionCallAnalyzer::taintCallOfUnknownCallable())
     *
     * @psalm-pure
     */
    private static function isCallResult(string $id): bool
    {
        return str_starts_with($id, DataFlowNode::CLOSURE_RESULT . ' from ');
    }

    /**
     * The node of the body a specialized node enters and the call it is specialized for
     *
     * @return array{string, string}|null
     * @psalm-pure
     */
    private static function splitSpecialization(string $id): ?array
    {
        $separator = strpos($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR);

        return $separator === false ? null : [
            substr($id, 0, $separator),
            substr($id, $separator + strlen(TaintFlowGraph::SPECIALIZATION_SEPARATOR)),
        ];
    }
}
