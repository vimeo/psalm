<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\NodeTable;
use Psalm\Internal\DataFlow\Path;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type\TaintKind;

use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_pop;
use function array_reverse;
use function array_search;
use function array_slice;
use function array_values;
use function asort;
use function count;
use function ctype_digit;
use function explode;
use function implode;
use function is_string;
use function ksort;
use function max;
use function mb_strimwidth;
use function min;
use function preg_match;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function strspn;
use function strtolower;
use function substr;

use const SORT_STRING;

/**
 * Finds the strings written in the code that the sinks of keys (see TaintKind::HARDCODED_SECRET) may be given.
 *
 * Nearly every string of a code base is written in the code and few places take keys, so the strings aren't sources of
 * the taint graph: the search goes backwards from each sink, on the paths the analysis made for the other taints, and
 * reads the code at the nodes it reaches (see WrittenCode), where a literal, a constant or a default value may be. The
 * graph stays the same as without it, so it can't change what is reported of the other taints.
 *
 * A state of the search is a node, the keys what is searched has in it (see getKeysBefore()) and a context: that of
 * what a function-like returns with the keys, shared by the calls it was entered from, or 0. The search leaves a
 * context through the arguments of those calls only. In 0, where nothing was entered, it leaves the body of a
 * function-like through the arguments of all its calls. What all the calls share, such as a property, is searched in 0
 * too.
 *
 * @internal
 */
final class HardcodedSecretSearch
{
    /** The options of builtin functions that are salts, by the parameter taking them */
    public const OPTION_SINKS = ['password_hash#3' => 'salt'];

    /** Openssl reads the key from the file at the path that follows */
    private const FILE_SCHEME = 'file://';

    /**
     * What is in more arrays, objects or strings encoding them than this isn't searched, as the documentation of
     * TaintedHardcodedSecret says: a loop putting an array into itself would add keys forever
     */
    private const MAX_KEYS = 8;

    /** The value as a whole: the key is computed from it, with nothing else that isn't written in the code */
    private const WHOLE = '**';
    /** The item fetched under a key that isn't known: only an array all written in the code has it for sure */
    private const ANY_KEY = '*';
    /** What a string is decoded to */
    private const SERIALIZED = 's';
    /**
     * An item stored under a key that isn't known, followed by the marker of the loop it is the key of, '|' and the key
     * fetched: only the same loop over another array has the item under it
     */
    private const UNKNOWN_KEY = '?';
    /** A property, followed by its name. The other keys are those of arrays, quoted. */
    private const PROPERTY = '->';

    private readonly WrittenCode $code;

    private readonly ProjectAnalyzer $project_analyzer;

    /** @var array<string, bool> see isFollowedFrom() */
    private array $followed_files = [];

    /** @var array<string, string|list<string>> the nodes with a path to each node: a single one is kept as its id */
    private array $origins = [];

    /**
     * The context, the node, the keys (the outermost last), the state it was reached from, which is nearer to the sink
     * (-1 for the sink, -2 for what a function-like returns: see $contexts), and the state at the call left to reach it
     * or -1
     *
     * @var list<array{int, string, list<string>, int, int}>
     */
    private array $states = [];

    /** @var array<string, int> the states by their context, node and keys */
    private array $known_states = [];

    /**
     * The function-like, its calls entered, by their specialization keys, with their states, and the nodes of its
     * parameters reached, with theirs
     *
     * @var list<array{string, list<array{string, int}>, list<array{string, int}>}>
     */
    private array $contexts = [];

    /** @var array<string, int> the contexts by their node and keys */
    private array $known_contexts = [];

    /** @var array<int, WrittenExpr> the default values of the parameters, by the states at their variables */
    private array $defaults = [];

    /** @var array<string, array{string, ?CodeLocation, int}> label, location and state of what was found */
    private array $found = [];

    /** How many literals were read, whether found already or not */
    private int $read_literals = 0;

    /**
     * @param array<string, array<string, Path>> $edges
     * @param array<string, string|DataFlowNode> $nodes
     * @param array<string, string|DataFlowNode> $sources
     * @param array<string, array<string, string>> $specializations
     * @param array<string, true> $shared_state
     * @param array<string, array<string, true>> $generator_sends what is sent => the generators it may be sent to
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly NodeTable $table,
        private readonly array $edges,
        private readonly array $nodes,
        private readonly array $sources,
        private readonly array $specializations,
        private readonly array $shared_state,
        private readonly array $generator_sends,
    ) {
        $this->code = new WrittenCode($codebase);
        $this->project_analyzer = ProjectAnalyzer::getInstance();

        foreach ($edges as $from_id => $destinations) {
            foreach ($destinations as $to_id => $_) {
                if (!isset($this->origins[$to_id])) {
                    $this->origins[$to_id] = $from_id;
                } elseif (is_string($this->origins[$to_id])) {
                    $this->origins[$to_id] = [$this->origins[$to_id], $from_id];
                } else {
                    $this->origins[$to_id][] = $from_id;
                }
            }
        }
    }

    /**
     * The strings written in the code the node $sink_id may be given under $keys: their label, their location and the
     * ids of the nodes from them to the sink
     *
     * @param list<string> $keys
     * @return list<array{string, ?CodeLocation, list<string>}>
     */
    public function find(string $sink_id, array $keys): array
    {
        $this->states = $this->known_states = $this->known_contexts = $this->found = $this->defaults = [];
        $this->contexts = [['', [], []]];
        $this->reach(0, $sink_id, $keys, -1);

        for ($visited = 0; $visited < count($this->states); $visited += count($step)) {
            // the states reached in as many steps, file by file, so that few files are parsed again
            $step = [];
            for ($state = $visited; $state < count($this->states); $state++) {
                $row = $this->nodes[$this->states[$state][1]] ?? null;
                $step[$state] = $row === null ? '' : (string) $this->table->getFilePath($row);
            }
            asort($step, SORT_STRING);

            foreach ($step as $state => $_) {
                $this->visit($state);
            }
        }

        ksort($this->found, SORT_STRING);
        $found = [];
        foreach ($this->found as [$label, $location, $state]) {
            $found[] = [$label, $location, $this->getTrail($state)];
        }

        return $found;
    }

    /** @return list<string> the ids of the nodes from that of $state to the sink */
    private function getTrail(int $state): array
    {
        $trail = [];
        $calls = [];

        while ($state !== -1) {
            [$context, $id, , $next, $call] = $this->states[$state];
            if (($trail[count($trail) - 1] ?? null) !== $id) {
                $trail[] = $id;
            }
            if ($call !== -1) {
                $calls[] = $call;
            }
            if ($context !== 0 && $next === -2) {
                $next = array_pop($calls) ?? $this->contexts[$context][1][0][1];
            }
            $state = $next;
        }

        return $trail;
    }

    /** @param list<string> $keys */
    private function reach(int $context, string $id, array $keys, int $next, int $call = -1): void
    {
        $key = $context . "\0" . $id . "\0" . implode("\0", $keys);

        if (!isset($this->known_states[$key])) {
            $this->known_states[$key] = count($this->states);
            $this->states[] = [$context, $id, $keys, $next, $call];
        }
    }

    private function visit(int $state): void
    {
        [$context, $id, $keys] = $this->states[$state];
        $pos = strpos($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR);
        $base_id = $pos === false ? $id : substr($id, 0, $pos);
        $call = $pos === false ? null : substr($id, $pos + strlen(TaintFlowGraph::SPECIALIZATION_SEPARATOR));
        $is_param = self::isGiven($base_id);
        $place = $this->getPlace($id);

        if ($state !== 0 && $place[1] !== null && !$this->isFollowedFrom($place[1])) {
            return;
        }

        // a source declared by an annotation
        $source = $this->sources[$id] ?? null;
        $taints = $source === null ? 0 : $this->table->getTaints($source);
        if ($taints > 0 && ($taints & TaintKind::HARDCODED_SECRET) !== 0 && ($keys === [] || $keys === [self::WHOLE])) {
            $this->found[$id] ??= [$this->table->getLabel($source), $this->table->getLocation($source), $state];
        }

        if (!$is_param && $this->code->isBuiltinFunction($base_id)) {
            $call_expr = $call === null ? null : $this->code->getCall($base_id, $call);
            if ($call_expr !== null) {
                $this->readCall($state, $call_expr, $keys);

                return;
            }
            if ($keys === [] || $keys === [self::WHOLE]) {
                return;
            }
        }

        $top = $keys[count($keys) - 1] ?? '';
        $is_unpacked = str_starts_with($id, 'unpacked-value from ')
            && str_starts_with($top, self::UNKNOWN_KEY . '|')
            && !ctype_digit(substr($top, 3, -1));

        foreach ($this->readNode($state, $id, $place, $keys, (array) ($this->origins[$id] ?? [])) as $origin_id) {
            $path = $this->edges[$origin_id][$id];
            // what the types remove, or a complement, isn't an escape of this taint
            if ($path->removed_taints > 0 && ($path->removed_taints & TaintKind::HARDCODED_SECRET) !== 0) {
                continue;
            }
            // an array unpacked into another keeps its string keys
            $origin_keys = $is_unpacked && str_starts_with($path->type, 'arrayvalue-fetch')
                ? [...array_slice($keys, 0, -1), substr($top, 2)]
                : self::getKeysBefore($keys, $path->type);
            if ($origin_keys !== null) {
                $shared = $context !== 0 && ($this->isShared($origin_id) || $this->isShared($id));
                $this->reach($shared ? 0 : $context, $origin_id, $origin_keys, $state);
            }
        }

        if ($this->generator_sends !== [] && str_ends_with($base_id, ' sent')) {
            $this->reachSent($state, substr($base_id, 0, -strlen(' sent')), $keys);
        }

        if ($call !== null) {
            if (!$is_param) {
                $this->enterCall($state, $base_id, $call, $keys);
            }

            return;
        }

        if (!isset($this->specializations[$id])) {
            return;
        }

        if ($context !== 0 && self::getFunction($id) === $this->contexts[$context][0]) {
            $this->contexts[$context][2][] = [$id, $state];
            foreach ($this->contexts[$context][1] as [$caller_call, $caller_state]) {
                $this->leaveCall($id, $state, $caller_call, $caller_state);
            }
        } elseif ($is_param) {
            // the graphs of the forked workers are merged in any order
            $specialized_ids = $this->specializations[$id];
            sort($specialized_ids, SORT_STRING);
            foreach ($specialized_ids as $specialized_id) {
                $this->reach(0, $specialized_id, $keys, $state);
            }
        }
    }

    /**
     * Goes on from what is sent to the generators the function $function_id returns, as long as they are only assigned,
     * given and returned
     *
     * @param list<string> $keys
     */
    private function reachSent(int $state, string $function_id, array $keys): void
    {
        $generators = [$function_id => true, ...array_fill_keys($this->specializations[$function_id] ?? [], true)];
        $ids = array_keys($generators);

        while (($id = array_pop($ids)) !== null) {
            foreach ($this->edges[$id] ?? [] as $to_id => $path) {
                if (!isset($generators[$to_id]) && self::getKeysBefore([], $path->type) === []) {
                    $generators[$to_id] = true;
                    $ids[] = $to_id;
                }
            }
        }

        foreach ($this->generator_sends as $sent_id => $generator_ids) {
            if (array_intersect_key($generator_ids, $generators) !== []) {
                $this->reach(0, $sent_id, $keys, $state);
            }
        }
    }

    /**
     * Goes on from what the function-like $base_id returns to the call $call at $state
     *
     * @param list<string> $keys
     */
    private function enterCall(int $state, string $base_id, string $call, array $keys): void
    {
        $key = $base_id . "\0" . implode("\0", $keys);
        $context = $this->known_contexts[$key] ??= count($this->contexts);

        if ($context === count($this->contexts)) {
            $this->contexts[] = [self::getFunction($base_id), [], []];
        }

        $this->contexts[$context][1][] = [$call, $state];
        $this->reach($context, $base_id, $keys, -2);

        foreach ($this->contexts[$context][2] as [$param_id, $param_state]) {
            $this->leaveCall($param_id, $param_state, $call, $state);
        }
    }

    /**
     * Goes on from the node $param_id of a parameter to the argument of $call, or to the default value if the call
     * leaves it out
     */
    private function leaveCall(string $param_id, int $param_state, string $call, int $caller_state): void
    {
        $id = $this->specializations[$param_id][$call] ?? null;
        if ($id !== null) {
            $this->reach(
                $this->states[$caller_state][0],
                $id,
                $this->states[$param_state][2],
                $param_state,
                $caller_state,
            );

            return;
        }

        $next = $this->states[$param_state][3];
        if (isset($this->defaults[$next])) {
            $this->read($next, $this->defaults[$next], $this->states[$next][2]);
        }
    }

    /**
     * Whether $id is the id of what the calls of a function-like give it, rather than of what they get from it
     *
     * @psalm-pure
     */
    private static function isGiven(string $id): bool
    {
        return str_starts_with($id, '$this in ')
            || str_starts_with($id, '$this of ')
            || str_ends_with($id, ' sent')
            || (str_contains($id, '#') && !str_ends_with($id, ' out') && !str_contains($id, ' call#'));
    }

    /**
     * What tells the function-like of a node of a parameter, of its object or of what it returns from the others
     *
     * @psalm-pure
     */
    private static function getFunction(string $id): string
    {
        if (preg_match('/^\$this (?:in|out of) (.+) from /', $id, $matches) === 1) {
            return strtolower($matches[1]);
        }

        if (preg_match('/^(.+) sent$/D', $id, $matches) === 1) {
            return $matches[1];
        }

        $pos = strpos($id, '#');
        if ($pos === false) {
            return $id;
        }
        $end = $pos + 1 + strspn($id, '0123456789', $pos + 1);
        foreach ([' out', ' call', ' variadic'] as $suffix) {
            if (str_starts_with(substr($id, $end), $suffix)) {
                $end += strlen($suffix);
            }
        }

        return substr($id, 0, $pos) . substr($id, $end);
    }

    /**
     * Whether the node $id is of what all the calls share: what one of them gives it, any other may get
     *
     * @psalm-mutation-free
     */
    private function isShared(string $id): bool
    {
        return isset($this->shared_state[$id]) || $id === '$_SESSION' || DataFlowNode::isPropertyOrGlobal($id);
    }

    /**
     * The keys a value had before a path of type $path_type, if it has $keys after, null if it can't come from there:
     * the reverse of what the resolution does (see TaintFlowResolution)
     *
     * @param list<string> $keys
     * @return list<string>|null
     * @psalm-pure
     */
    private static function getKeysBefore(array $keys, string $path_type): ?array
    {
        $top = $keys[count($keys) - 1] ?? null;

        if (str_starts_with($path_type, 'arraykey-')) {
            return null;
        }

        if (str_starts_with($path_type, 'arrayvalue-overwrite-')) {
            return $top === substr($path_type, strlen('arrayvalue-overwrite-')) ? null : $keys;
        }

        if ($path_type === DataFlowGraph::UNSERIALIZATION_PATH_TYPE
            || $path_type === DataFlowGraph::TEXT_UNSERIALIZATION_PATH_TYPE
        ) {
            $keys[] = self::SERIALIZED;
        } elseif ($path_type === DataFlowGraph::SERIALIZATION_PATH_TYPE) {
            if ($top === self::SERIALIZED) {
                array_pop($keys);
            } elseif ($top === null || $top === self::WHOLE) {
                return [self::WHOLE];
            } else {
                return null;
            }
        } elseif (str_starts_with($path_type, 'arrayvalue-assignment')) {
            $key = substr($path_type, strlen('arrayvalue-assignment'));
            if ($top === null) {
                return $keys;
            }
            array_pop($keys);
            if ($key === '' || $key[0] === '@') {
                if ($top[0] === self::UNKNOWN_KEY || $top === self::WHOLE || $top === self::SERIALIZED) {
                    return null;
                }
                $keys[] = self::UNKNOWN_KEY . $key . '|' . $top;
            } elseif ($top !== substr($key, 1)) {
                return null;
            }
        } elseif (str_starts_with($path_type, 'arrayvalue-fetch')) {
            $key = substr($path_type, strlen('arrayvalue-fetch'));
            $is_unknown = $top !== null && $top[0] === self::UNKNOWN_KEY;
            if ($key !== '' && $key[0] === '-') {
                $key = substr($key, 1);
                if ($is_unknown) {
                    return null;
                }
                $keys[] = DataFlowGraph::isKnownExactly($key) ? $key : self::ANY_KEY;
            } elseif (!$is_unknown) {
                $keys[] = self::ANY_KEY;
            } else {
                array_pop($keys);
                $keys[] = $key !== '' && str_starts_with($top, self::UNKNOWN_KEY . $key . '|')
                    ? substr($top, strlen($key) + 2)
                    : self::ANY_KEY;
            }
        } elseif (str_starts_with($path_type, 'property-fetch-')) {
            $keys[] = self::PROPERTY . substr($path_type, strlen('property-fetch-'));
        } elseif (str_starts_with($path_type, 'property-assignment-')) {
            if ($top !== self::PROPERTY . substr($path_type, strlen('property-assignment-'))) {
                return null;
            }
            array_pop($keys);
        }

        return count($keys) > self::MAX_KEYS ? null : $keys;
    }

    /**
     * The label of the node $id, its file and its offsets there
     *
     * @return array{string, ?string, int, int}
     */
    private function getPlace(string $id): array
    {
        $row = $this->nodes[$id] ?? $this->nodes[min($this->specializations[$id] ?? [''])] ?? null;
        $file_path = $row === null ? null : $this->table->getFilePath($row);

        if ($file_path !== null) {
            return [$this->table->getLabel($row), $file_path, ...$this->table->getRawBounds($row)];
        }

        // the analysis doesn't add the nodes of some literals, as no taint goes through them
        $place = $this->code->getPlace($id);
        if ($place !== null) {
            return $place;
        }

        $location = str_contains($id, '::') ? null : $this->code->getFunction($id)?->location;

        return $location === null
            ? ['', null, 0, 0]
            : ['', $location->file_path, $location->raw_file_start, $location->raw_file_end];
    }

    /**
     * Whether flows are followed from the code of a file, as TaintFlowResolution::isWalkedFrom() says: not in project
     * files where tainted input isn't reported
     */
    private function isFollowedFrom(string $file_path): bool
    {
        return $this->followed_files[$file_path] ??= !$this->project_analyzer->canReportIssues($file_path)
            || $this->codebase->config->reportIssueInFile('TaintedInput', $file_path);
    }

    /**
     * Reads the code at the node $id, for what it is given there that has no path to it, as no taint goes through it
     *
     * @param array{string, ?string, int, int} $place see getPlace()
     * @param list<string> $keys
     * @param list<string> $origins
     * @return list<string> those to follow
     */
    private function readNode(int $state, string $id, array $place, array $keys, array $origins): array
    {
        [$label, $file_path, $start, $end] = $place;

        if ($file_path === null) {
            $default = preg_match('/^(.+) static \$(\w+)$/D', $id, $matches) === 1
                ? $this->code->getStaticVariable($matches[1], $matches[2])
                : (DataFlowNode::isPropertyOrGlobal($id) ? $this->code->getPropertyDefault($id) : null);
            if ($default !== null) {
                $this->read($state, $default, $keys);
            }

            return $origins;
        }

        if (str_contains($id, '#') && !str_contains($id, ' from ')) {
            return $origins;
        }

        $around = $this->code->getNodesAround($file_path, $start, $end);
        $class = WrittenCode::getClass($around);

        // an item of an array literal
        if (str_starts_with($label, 'array[')) {
            $item = $around[count($around) - 1] ?? null;
            $item = $item instanceof Node\ArrayItem ? $item->value : $item;

            if ($item instanceof Expr && array_pop($keys) === substr($label, strlen('array['), -1)) {
                $this->read($state, new WrittenExpr($item, $file_path, $class), $keys);
            }

            return $origins;
        }

        // what is fetched from the expression
        if (preg_match('/^(?:destructured\[|array(?:key|value)-|unpacked-|foreach |array$)/D', $label) === 1) {
            return $origins;
        }

        if (!str_contains($id, ' from ')) {
            // enterCall() goes on from what the function returns to all its calls
            if (str_contains($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR)) {
                return $origins;
            }

            // the literals a function returns have no path to it, which would say what its return is escaped for
            $removed_taints = $this->code->getFunction($id)->removed_taints ?? 0;
            if ($removed_taints > 0 && ($removed_taints & TaintKind::HARDCODED_SECRET) !== 0) {
                return [];
            }

            foreach (WrittenCode::getReturned($around) as $returned) {
                $this->read($state, new WrittenExpr($returned, $file_path, $class), $keys);
            }

            return $origins;
        }

        // the name of a constant is where its fetch is
        while ($around !== [] && !$around[count($around) - 1] instanceof Expr) {
            array_pop($around);
        }

        $node = $around[count($around) - 1] ?? null;
        $parent = $around[count($around) - 2] ?? null;

        if ($node === null || $node->getStartFilePos() !== $start || $node->getEndFilePos() !== $end) {
            return $origins;
        }

        if (!$node instanceof Expr) {
            return $origins;
        }

        $value = new WrittenExpr($node, $file_path, $class);

        // the arrays a call of array_map() gives the callable the values of
        if ($label === 'array_map arguments') {
            $offset = $this->getGivenOffset($state) ?? 0;
            $argument = $node instanceof Expr\FuncCall ? $node->getRawArgs()[$offset] ?? null : null;
            if ($argument instanceof Node\Arg && !$argument->unpack) {
                $this->read($state, $value->with($argument->value), [...$keys, self::ANY_KEY]);
            }

            return $origins;
        }

        if (str_starts_with($label, 'call to ')) {
            $unpacked = strpos($label, ' unpacked #');
            if ($unpacked !== false) {
                $keys[] = "'" . ((int) substr($label, $unpacked + strlen(' unpacked #')) - 1) . "'";
                $this->read($state, $value, $keys);

                return $origins;
            }

            $index = $parent instanceof Node\Arg && $parent->unpack
                ? $this->getUnpackedIndex($state, $around)
                : null;
            if ($index !== null) {
                $this->read($state, $value, [...$keys, "'" . $index . "'"]);

                // each argument unpacked has a node of its own, which the call takes them all from
                return array_values(array_filter(
                    $origins,
                    static fn(string $origin_id): bool => preg_match('/\[(\d+)\] from /', $origin_id, $matches) !== 1
                        || (int) $matches[1] === $index,
                ));
            }

            return $this->read($state, $value, $keys) ? $origins : [];
        }

        // the default value of a parameter: that of the calls leaving it out (see leaveCall()), or of any call
        if ($parent instanceof Node\Param && $parent->var === $node) {
            if ($parent->default !== null) {
                $default = $value->with($parent->default);
                $this->defaults[$state] = $default;
                if ($this->states[$state][0] === 0) {
                    $this->read($state, $default, $keys);
                }
            }

            return $origins;
        }

        if (($parent instanceof Expr\Assign
                || $parent instanceof Expr\AssignRef
                || $parent instanceof Expr\AssignOp\Coalesce)
            && $parent->var === $node
        ) {
            $this->read($state, $value->with($parent->expr), $keys);

            return $origins;
        }

        if ($parent instanceof Expr\AssignOp && $parent->var === $node) {
            return $parent instanceof Expr\AssignOp\Concat && $this->code->isWritten($value->with($parent->expr))
                ? $origins
                : [];
        }

        if (str_starts_with($label, 'sent to the generator')) {
            return $this->read($state, $value, $keys) ? $origins : [];
        }

        if ($parent instanceof Node\StaticVar && $parent->default !== null) {
            $this->read($state, $value->with($parent->default), $keys);

            return $origins;
        }

        if ($parent instanceof Stmt\Foreach_ && $parent->valueVar === $node) {
            $this->read($state, $value->with($parent->expr), [...$keys, self::ANY_KEY]);

            return $origins;
        }

        if ($parent instanceof Node\ArrayItem && $parent->value === $node) {
            $this->readDestructured($state, $around, $value, $keys);

            return $origins;
        }

        return $this->read($state, $value, $keys) ? $origins : [];
    }

    /**
     * The index in the array unpacked into the arguments of a call of the one given to the parameter $state leads to
     *
     * @param list<Node> $around
     */
    private function getUnpackedIndex(int $state, array $around): ?int
    {
        $offset = $this->getGivenOffset($state);
        $arg = $around[count($around) - 2] ?? null;
        $call = $around[count($around) - 3] ?? null;

        if ($offset === null || !$call instanceof Expr\CallLike) {
            return null;
        }

        $index = $offset - (int) array_search($arg, $call->getRawArgs(), true);

        return $index < 0 ? null : $index;
    }

    /**
     * The offset of the parameter the node of $state is given to, null if it isn't given to one
     */
    private function getGivenOffset(int $state): ?int
    {
        $next = $this->states[$state][3];

        return preg_match('/#(\d+)/', $next < 0 ? '' : $this->states[$next][1], $matches) === 1
            ? (int) $matches[1] - 1
            : null;
    }

    /**
     * Reads what the variable $value gets from the arrays destructured into those of $around
     *
     * @param list<Node> $around
     * @param list<string> $keys
     */
    private function readDestructured(int $state, array $around, WrittenExpr $value, array $keys): void
    {
        for ($i = count($around) - 2; $i > 1; $i -= 2) {
            $item = $around[$i];
            $list = $around[$i - 1];
            $parent = $around[$i - 2];

            if (!$item instanceof Node\ArrayItem || !($list instanceof Expr\List_ || $list instanceof Expr\Array_)) {
                return;
            }

            $key = $item->key === null
                ? "'" . (int) array_search($item, $list->items, true) . "'"
                : $this->code->getKey($value->with($item->key));
            if ($key === null) {
                return;
            }
            $keys[] = $key;

            if ($parent instanceof Expr\Assign && $parent->var === $list) {
                $this->read($state, $value->with($parent->expr), $keys);
            } elseif ($parent instanceof Stmt\Foreach_ && $parent->valueVar === $list) {
                $this->read($state, $value->with($parent->expr), [...$keys, self::ANY_KEY]);
            }
        }
    }

    /**
     * Reads a value: whether the paths of the graph into it are to be followed too
     *
     * @param list<string> $keys
     */
    private function read(int $state, WrittenExpr $value, array $keys): bool
    {
        $expr = $value->expr;
        $is_whole = $keys === [] || $keys === [self::WHOLE];

        if ($expr instanceof Scalar\String_) {
            if ($is_whole && $expr->value !== '' && !str_starts_with($expr->value, self::FILE_SCHEME)) {
                $this->addFound($state, $value, "'" . mb_strimwidth($expr->value, 0, 32, '...') . "'");
            } else {
                $this->read_literals++;
            }

            return false;
        }

        if ($expr instanceof Scalar\InterpolatedString || $expr instanceof Expr\BinaryOp\Concat) {
            return $is_whole && $this->readJoined($state, $value, WrittenCode::getJoinedParts($value));
        }

        if ($expr instanceof Expr\Cast
            || $expr instanceof Expr\ErrorSuppress
            || $expr instanceof Expr\Assign
        ) {
            $this->read($state, $value->with($expr->expr), $keys);

            return true;
        }

        if ($expr instanceof Expr\Ternary) {
            $this->read($state, $value->with($expr->if ?? $expr->cond), $keys);
            $this->read($state, $value->with($expr->else), $keys);

            return true;
        }

        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            $this->read($state, $value->with($expr->left), $keys);
            $this->read($state, $value->with($expr->right), $keys);

            return true;
        }

        if ($expr instanceof Expr\Match_) {
            foreach ($expr->arms as $arm) {
                $this->read($state, $value->with($arm->body), $keys);
            }

            return true;
        }

        if ($expr instanceof Expr\Array_) {
            $this->readArray($state, $value, $expr, $keys);

            return true;
        }

        if ($expr instanceof Expr\ArrayDimFetch) {
            if ($is_whole && $this->code->isWritten($value)) {
                $this->addFound($state, $value, $this->code->getSnippet($value));
            } elseif ($expr->dim !== null) {
                $key = $this->code->getKey($value->with($expr->dim)) ?? self::ANY_KEY;
                $this->read($state, $value->with($expr->var), [...$keys, $key]);
            }

            return true;
        }

        if ($expr instanceof Expr\FuncCall) {
            if ($this->code->getBuiltinFunction($expr) !== null) {
                $this->readCall($state, $value, $keys);

                return false;
            }

            // a call returning only literals has no path to what takes it
            $function_id = $this->code->getDeclaredFunction($expr);
            if ($function_id !== null) {
                $this->enterCall(
                    $state,
                    $function_id,
                    $this->getFileName($value) . ':' . $expr->getStartFilePos(),
                    $keys,
                );
            }

            return true;
        }

        $constant = $this->code->getConstant($value);

        return $constant === null || ($this->code->read(
            $value,
            $constant,
            fn(WrittenExpr $constant_value): bool => $this->read($state, $constant_value, $keys),
        ) ?? true);
    }

    /**
     * Reads a string joined from $parts: all written in the code, or the only one of them that isn't known to be
     *
     * @param list<WrittenExpr> $parts
     */
    private function readJoined(int $state, WrittenExpr $value, array $parts): bool
    {
        $first = $parts[0] ?? null;
        $constant = $first === null ? null : $this->code->getConstant($first);
        $first_expr = ($constant ?? $first)?->expr;

        if ($first_expr instanceof Scalar\String_ && str_starts_with($first_expr->value, self::FILE_SCHEME)) {
            return false;
        }

        $others = [];
        foreach ($parts as $part) {
            if (!$this->code->isWritten($part)) {
                $others[] = $part;
            }
        }

        if ($others === []) {
            $this->readWritten($state, $value, $parts);

            return false;
        }

        if (count($others) > 1) {
            return false;
        }

        $this->read($state, $others[0], [self::WHOLE]);

        return true;
    }

    /**
     * Reads $value, all written in the code: the literal it is computed from, or itself if there are several or none
     *
     * @param list<WrittenExpr> $values what it is computed from
     */
    private function readWritten(int $state, WrittenExpr $value, array $values): void
    {
        if (count($values) === 1) {
            $read = $this->read_literals;
            $this->read($state, $values[0], [self::WHOLE]);

            if ($this->read_literals !== $read) {
                return;
            }
        }

        $this->addFound($state, $value, $this->code->getSnippet($value));
    }

    /** @param list<string> $keys */
    private function readArray(int $state, WrittenExpr $value, Expr\Array_ $array, array $keys): void
    {
        $key = array_pop($keys);

        if ($key === null) {
            // openssl takes a private key and its passphrase in an array, and no other sink takes one
            foreach (count($array->items) === 2 ? $array->items : [] as $item) {
                if ($item->key === null && !$item->unpack) {
                    $this->read($state, $value->with($item->value), []);
                }
            }

            return;
        }

        if ($key === self::ANY_KEY || ($key === self::WHOLE && $keys === [])) {
            $values = $this->getWrittenValues($value, $key === self::WHOLE ? null : array_reverse($keys));
            if ($values !== null && $values !== []) {
                $this->readWritten($state, count($values) === 1 ? $values[0] : $value, $values);
            }

            return;
        }

        $found = $this->getItem($value, $array, $key);
        if ($found !== null) {
            $this->read($state, $value->with($found->value), $found->unpack ? [...$keys, $key] : $keys);
        }
    }

    /**
     * The item of $array under $key, or the array unpacked that may have it, null if it isn't known
     */
    private function getItem(WrittenExpr $value, Expr\Array_ $array, string $key): ?Node\ArrayItem
    {
        $index = 0;
        $found = null;
        foreach ($array->items as $item) {
            if ($item->unpack) {
                // an item unpacked may have the key, unless one written after it does
                $found = $item;
                $index = null;
                continue;
            }
            if ($item->key === null) {
                $item_key = $index === null ? null : "'" . $index . "'";
                $index = $index === null ? null : $index + 1;
            } else {
                $item_key = $this->code->getKey($value->with($item->key));
                $number = $item_key === null ? '' : substr($item_key, 1, -1);
                if ($index !== null && (string) (int) $number === $number) {
                    $index = max($index, (int) $number + 1);
                }
            }
            if ($item_key === $key) {
                $found = $item;
            } elseif ($item_key === null && $found === null) {
                return null;
            }
        }

        return $found;
    }

    /**
     * The values an array has under $keys in each of its items, if they are all written in the code
     *
     * @param list<string>|null $keys null for all it holds
     * @return list<WrittenExpr>|null
     */
    private function getWrittenValues(WrittenExpr $value, ?array $keys): ?array
    {
        $constant = $this->code->getConstant($value);
        if ($constant !== null) {
            return $this->code->read(
                $value,
                $constant,
                fn(WrittenExpr $constant_value): ?array => $this->getWrittenValues($constant_value, $keys),
            );
        }

        if (!$value->expr instanceof Expr\Array_) {
            return null;
        }

        $values = [];
        foreach ($value->expr->items as $item) {
            if ($item->unpack) {
                return null;
            }
            $item_value = $value->with($item->value);
            foreach ($keys ?? [] as $i => $key) {
                if ($key === self::WHOLE) {
                    continue;
                }
                $key_constant = $this->code->getConstant($item_value);
                $item_value = $key_constant ?? $item_value;
                if (!$item_value->expr instanceof Expr\Array_) {
                    return null;
                }
                $key_item = $this->getItem($item_value, $item_value->expr, $key);
                if ($key_item === null || $key_item->unpack) {
                    return null;
                }
                $item_value = $item_value->with($key_item->value);
            }
            if (!$this->code->isWritten($item_value)) {
                return null;
            }
            $values[] = $item_value;
        }

        return $values;
    }

    /**
     * Goes on from what a builtin function returns to its arguments: those its result has the keys of, or, if it only
     * depends on its arguments, the only one that isn't known to be written in the code. A key derived from another is
     * as secret as that one, whatever else it is derived from.
     *
     * @param list<string> $keys
     */
    private function readCall(int $state, WrittenExpr $value, array $keys): void
    {
        /** @var Expr\FuncCall $call */
        $call = $value->expr;
        $function_id = (string) $this->code->getBuiltinFunction($call);
        $is_whole = $keys === [] || $keys === [self::WHOLE];
        $args = $call->getArgs();

        [$flows, $params] = $this->getFlows($function_id);

        if ($is_whole && $this->code->isWritten($value)) {
            $flowing = array_map(
                static fn(Node\Arg $arg): WrittenExpr => $value->with($arg->value),
                array_values(array_intersect_key($args, $flows)),
            );
            $this->readWritten($state, $value, $flowing);

            return;
        }

        if ($is_whole && !$this->code->isComputed($function_id)) {
            return;
        }

        $context = $this->states[$state][0];
        $specialization_key = $this->getFileName($value) . ':' . $call->getStartFilePos();
        $others = [];

        foreach ($args as $i => $arg) {
            $offset = $i;
            if ($arg->name !== null) {
                foreach ($params as $param_offset => $param) {
                    if ($param->name === $arg->name->toString()) {
                        $offset = $param_offset;
                    }
                }
            }

            $last = count($params) - 1;
            $is_variadic = $offset > $last && ($params[$last] ?? null)?->is_variadic === true;
            $flow = $flows[$is_variadic ? $last : $offset] ?? null;
            $sinks = InternalCallMapHandler::getParamTaintSinks($function_id, $offset) & TaintKind::HARDCODED_SECRET;

            if ($is_whole && ($flow !== null || $sinks !== 0) && !$this->code->isWritten($value->with($arg->value))) {
                if ($sinks !== 0) {
                    // a key derived from another
                    return;
                }
                $others[] = [$offset, $flow];
            } elseif (!$is_whole && $flow !== null) {
                $others[] = [$offset, $flow];
            }
        }

        if ($is_whole && count($others) > 1) {
            return;
        }

        foreach ($others as [$offset, $flow]) {
            foreach (explode('|', $flow) as $steps) {
                $arg_keys = $is_whole ? [self::WHOLE] : $keys;
                foreach (array_reverse(explode('+', $steps)) as $step) {
                    $arg_keys = $arg_keys === null ? null : self::getKeysBefore($arg_keys, $step);
                }
                if ($arg_keys !== null) {
                    $id = $function_id . '#' . ($offset + 1) . TaintFlowGraph::SPECIALIZATION_SEPARATOR
                        . $specialization_key;
                    $this->reach($context, $id, $arg_keys, $state);
                }
            }
        }
    }

    /**
     * The paths from the parameters of a builtin function to what it returns, by their offset, and its parameters
     *
     * @return array{array<int, string>, list<FunctionLikeParameter>}
     */
    private function getFlows(string $function_id): array
    {
        if ($this->codebase->functions->hasStubbedFunction($function_id)) {
            $storage = $this->codebase->functions->getAllStubbedFunctions()[$function_id];

            return [$storage->return_source_params, $storage->params];
        }

        $params = InternalCallMapHandler::getCallablesFromCallMap($function_id)[0]->params ?? [];

        return [InternalCallMapHandler::getReturnTaintFlows($function_id, $params), $params];
    }

    /**
     * The name of the file of $value in the ids of nodes
     */
    private function getFileName(WrittenExpr $value): string
    {
        return strtolower($this->codebase->config->shortenFileName($value->file_path));
    }

    private function addFound(int $state, WrittenExpr $value, string $label): void
    {
        $this->read_literals++;
        $id = $value->file_path . ':' . $value->expr->getStartFilePos() . '-' . $value->expr->getEndFilePos();
        $this->found[$id] ??= [$label, $this->code->getLocation($value), $state];
    }
}
