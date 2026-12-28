<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Closure;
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
use function array_key_first;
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
use function in_array;
use function ksort;
use function max;
use function mb_strimwidth;
use function min;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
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
 * too. The graph only tells the calls apart of the function-likes it specializes: those of the others, and of the
 * dispatches of virtual calls, are found in the code (see getCallGiving()), and all followed if they can't be.
 *
 * The key of a MAC computed with a plain hash (`md5(SECRET . $data)`) is a part of what is hashed: the search for one
 * goes back from the comparison checking the MAC to the hash, and from there looks for a string written in the code
 * joined into the data (see findKeyOfMac()).
 *
 * @psalm-import-type WrittenCall from WrittenCode
 * @internal
 */
final class HardcodedSecretSearch
{
    /** The options of builtin functions that are salts, by the parameter taking them */
    public const OPTION_SINKS = ['password_hash#3' => 'salt'];

    /** Openssl reads the key from the file at the path that follows */
    private const FILE_SCHEME = 'file://';

    /**
     * How many of the innermost keys of a value a state has: what may be under them is remembered for all the values
     * with the same ones (see $outer_keys), as a function calling itself for the items of its argument would add keys
     * forever. What is in more arrays, objects or strings encoding them is still found, along with what the others with
     * the same innermost keys are in.
     */
    private const EXACT_KEYS = 2;

    /**
     * How many states the search of a sink visits, nearest to the sink first: through the getters every part of a code
     * base shares (a cache, a configuration repository, a collection), the states reached grow with each step, and the
     * strings found that far are no keys (laravel's maintenance mode cookie reached the name of a cache store after
     * 107k states). The searches finding keys take a few hundred at most.
     */
    public const MAX_STATES = 1_000;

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
    /** A part of the value: a string written in the code joined with others into it is the key of a MAC */
    private const PART = '+';
    /** The value a hash, searched back from its comparison to the node of the hash (see findKeyOfMac()) */
    private const HASHED = '=';
    private const NO_KEYS = [self::WHOLE, self::ANY_KEY, self::SERIALIZED];
    /** What the ids of the nodes the virtual calls of a method share start with (see DataFlowNode::getForDispatch()) */
    private const DISPATCH = 'dispatch of ';
    /**
     * Stands for the other keys of a value with more than EXACT_KEYS, at the start of the list, followed by ANY_KEY if
     * one of them isn't known or is of a decoded string, and the innermost ones
     */
    private const OUTER_KEYS = '~';
    /** A property, followed by its name. The other keys are those of arrays, quoted. */
    private const PROPERTY = '->';

    /**
     * The letters and digits a string needs to be a part of a key: fewer are a separator, a delimiter or a short prefix
     * (`|`, `, `, `id`, `v2`) joined into most of what is hashed, while a key, even a poor one, has more
     */
    private const MIN_PART_LETTERS = 3;

    private const FORMAT_SPECIFIER = '%(?:\d+\$)?[-+ 0\'#]*(?:\*|\d+)?(?:\.(?:\*|\d+))?[bcdeEfFgGhHosuxX%]';

    /**
     * The name of a field and its `=`, labelling the value put right after it in the data hashed: where nothing but the
     * start of the string or a character base64 doesn't use is before it (see BASE64_KEY_END)
     */
    private const FIELD_LABEL = '(?<![A-Za-z0-9+\/])[\p{L}_][\p{L}\p{N}_.\-\[\]]*\s*=\s*';

    /**
     * What the end of a key encoded in base64 (padded with one `=`) can look like rather than a field's label: at least
     * 11 letters and digits, with an upper case letter or a digit, padded to a multiple of 4
     */
    private const BASE64_KEY_END = '/\A(?=.*[A-Z0-9])(?:[A-Za-z0-9]{4})*[A-Za-z0-9]{11}=\z/';

    /**
     * The keyed hashes => the offset of the parameter taking the data: the strings in the data don't key the MAC
     * (`hash_hmac('sha256', 'payment', $key)`)
     */
    private const MAC_DATA_PARAMS = ['hash_hmac' => 1];

    private WrittenCode $code;

    private readonly ProjectAnalyzer $project_analyzer;

    /** @var array<string, array{bool, bool}> see WrittenCode::getPossibleValues() */
    private array $possible_values = [];

    /** @var array<string, bool> see isFollowedFrom() */
    private array $followed_files = [];

    /** @var array<string, string|non-empty-list<string>> the nodes with a path to each node: a single one is kept as its id */
    private array $origins = [];

    /**
     * The context, the node, the keys (the outermost last), the state it was reached from, which is nearer to the sink
     * (-1 for the sink, -2 for what a function-like returns: see $contexts), and the state at the call left to reach it
     * or -1
     *
     * @var list<array{int, string, list<string>, int, int}>
     */
    private array $states = [];

    /** @var array<string, true> the context, the node and the keys of the states */
    private array $known_states = [];

    /**
     * The function-like, with those it is inherited from or by, its calls entered, with their states, and the nodes of
     * its parameters reached, with theirs. A call is its specialization key, the id of the dispatch running the
     * function-like, or a key of $calls.
     *
     * @var array<int, array{array<string, true>, list<array{string, int}>, list<array{string, int}>}>
     */
    private array $contexts = [];

    /** @var array<string, int> the contexts by their node and keys */
    private array $known_contexts = [];

    /** @var array<int, WrittenExpr> the default values of the parameters, by the states at their variables */
    private array $defaults = [];

    /** @var array<string, array{string, CodeLocation, int}> label, location and state of what was found */
    private array $found = [];

    /**
     * The parameters with a default value reached from the dispatches, by their context: the offset of the parameter
     * and the state at its variable
     *
     * @var array<int, list<array{int, int}>>
     */
    private array $dispatched_defaults = [];

    /**
     * The calls that may give a node what a function-like returns, by the ids of both, none if they aren't known
     *
     * @var array<string, list<WrittenCall>>
     */
    private array $calls = [];

    /** @var array<string, array<string, list<string>>> the nodes given to a parameter, by where they start */
    private array $arguments = [];

    /**
     * What OUTER_KEYS stands for, by its key: the lists of keys, with what goes on from each of them, including those
     * added later
     *
     * @var array<string, array{array<string, list<string>>, list<Closure(list<string>): void>}>
     */
    private array $outer_keys = [];

    /** How many literals were read, whether found already or not */
    private int $read_literals = 0;

    /** @var array<string, list<string>>|null the ids of the sources of hardcoded secrets, by their place in the code */
    private ?array $sources_by_place = null;

    /** The node of the hash the search for the key of a MAC goes back to, and from there to what it hashes */
    private ?string $hash_id = null;

    /**
     * @param array<string, array<string, Path>> $edges
     * @param array<string, string|DataFlowNode> $nodes
     * @param array<string, string|DataFlowNode> $sources
     * @param array<string, array<string, string>> $specializations
     * @param array<string, true> $shared_state
     * @param array<string, array<string, true>> $generator_sends what is sent => the generators it may be sent to
     * @psalm-capabilities read-props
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

        $this->origins = TaintFlowGraph::getOrigins($edges);
    }

    /**
     * The strings written in the code the node $sink_id may be given under $keys: their label, their location and the
     * ids of the nodes from them to the sink
     *
     * @param list<string> $keys
     * @return list<array{string, CodeLocation, list<string>}>
     */
    public function find(string $sink_id, array $keys): array
    {
        $this->reset();
        $this->reach(0, $sink_id, $keys, -1);

        return $this->search();
    }

    /**
     * What is found from the states reached: see find()
     *
     * @return list<array{string, CodeLocation, list<string>}>
     */
    private function search(): array
    {
        $this->visitStates();

        // the closures there hold this object, which would keep it and the graph in memory: PHP isn't told to collect
        // cycles
        $this->outer_keys = [];

        ksort($this->found, SORT_STRING);
        $found = [];
        foreach ($this->found as [$label, $location, $state]) {
            // an array all written in the code isn't reported with one of its items
            if (!$this->hasFoundIn($location)) {
                $found[] = [$label, $location, $this->getTrail($state)];
            }
        }

        return $found;
    }

    /**
     * Whether something was found in a part of the code at $location
     *
     * @psalm-mutation-free
     */
    private function hasFoundIn(CodeLocation $location): bool
    {
        foreach ($this->found as [, $other]) {
            if ($other->file_path === $location->file_path
                && $other->raw_file_start >= $location->raw_file_start
                && $other->raw_file_end <= $location->raw_file_end
                && $other->raw_file_end - $other->raw_file_start < $location->raw_file_end - $location->raw_file_start
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The nodes with a path to each node (see TaintFlowGraph::getOrigins())
     *
     * @return array<string, string|non-empty-list<string>>
     * @psalm-mutation-free
     */
    public function getOrigins(): array
    {
        return $this->origins;
    }

    /**
     * Lets go of the code read so far (see WrittenCode): the searches after read it again where they need it, which
     * keeps the memory to the files read last, as with a new HardcodedSecretSearch
     *
     * @psalm-external-mutation-free
     */
    public function forgetWrittenCode(): void
    {
        $this->code = new WrittenCode($this->codebase);
    }

    /**
     * A string written in the code joined into what a plain hash compared with something is computed from, the key of
     * a MAC: its label, its location and the ids of the nodes from it to the comparison, null if there is none.
     *
     * The search goes back from the operand $operand_id of the comparison, at $location, to the node $hash_id of the
     * hash, entering the calls returning it on the way: from what the hash is computed from, it leaves the
     * function-likes it entered only to those calls.
     *
     * @param list<string> $origin_ids the nodes flowing into the operand
     * @return array{string, CodeLocation, list<string>}|null
     */
    public function findKeyOfMac(
        string $hash_id,
        string $operand_id,
        CodeLocation $location,
        array $origin_ids,
    ): ?array {
        $this->hash_id = $hash_id;

        $this->reset();
        $this->reach(0, $operand_id, [self::HASHED], -1);
        $place = ['', $location->file_path, $location->raw_file_start, $location->raw_file_end];
        foreach ($origin_ids as $origin_id) {
            // what a function-like that isn't specialized returns goes to the operand: the call is the one there
            $call = $this->getCallGiving($operand_id, $place, $origin_id);
            if ($call !== null) {
                $this->enterCall(0, $origin_id, $call, [self::HASHED]);
            } else {
                $this->reach(0, $origin_id, [self::HASHED], 0);
            }
        }
        $found = $this->search();

        $this->hash_id = null;

        return $found[0] ?? null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function reset(): void
    {
        $this->states = $this->known_states = $this->known_contexts = $this->found = $this->outer_keys = [];
        $this->defaults = $this->dispatched_defaults = [];
        $this->contexts = [[[], [], []]];
    }

    /**
     * Visits the states reached, adding what it finds to $found
     */
    private function visitStates(): void
    {
        for ($visited = 0; $visited < count($this->states);) {
            // the states reached in as many steps, file by file, so that few files are parsed again
            $step = [];
            for ($state = $visited; $state < count($this->states); $state++) {
                $row = $this->nodes[$this->states[$state][1]] ?? null;
                $step[$state] = $row === null ? '' : (string) $this->table->getFilePath($row);
            }
            asort($step, SORT_STRING);

            foreach ($step as $state => $_) {
                if ($visited === self::MAX_STATES) {
                    break 2;
                }
                $this->visit($state);
                $visited++;
            }
        }
    }

    /**
     * @return list<string> the ids of the nodes from that of $state to the sink
     * @psalm-capabilities read-props
     */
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
                $next = array_pop($calls) ?? $this->contexts[$context][1][0][1] ?? -1;
            }
            $state = $next;
        }

        return $trail;
    }

    /** @param list<string> $keys */
    private function reach(int $context, string $id, array $keys, int $next, int $call = -1): void
    {
        // what the code writes to a property or a global variable, such as the default value of an option, isn't
        // joined into the data of a MAC by the code hashing it
        if (($keys[0] ?? '') === self::PART && DataFlowNode::isPropertyOrGlobal($id)) {
            return;
        }

        $keys = $this->shorten($keys);
        $key = $context . "\0" . $id . "\0" . implode("\0", $keys);

        if (isset($this->known_states[$key])) {
            return;
        }

        $this->known_states[$key] = true;
        if (self::areOuterKeys($keys)) {
            $this->withOuterKeys(
                $keys,
                fn(array $outer_keys) => $this->reach($context, $id, $outer_keys, $next, $call),
            );
        } else {
            $this->states[] = [$context, $id, $keys, $next, $call];
        }
    }

    /**
     * Whether nothing is left of $keys but what OUTER_KEYS stands for
     *
     * @param list<string> $keys
     * @psalm-assert-if-true list{string} $keys
     * @psalm-pure
     */
    private static function areOuterKeys(array $keys): bool
    {
        return count($keys) === 1 && str_starts_with($keys[0], self::OUTER_KEYS);
    }

    /**
     * Calls $go_on with each list of keys the only one of $keys stands for (see areOuterKeys())
     *
     * @param list{string} $keys
     * @param Closure[_](list<string>): void $go_on
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function withOuterKeys(array $keys, Closure $go_on): void
    {
        $this->outer_keys[$keys[0]][1][] = $go_on;
        foreach ($this->outer_keys[$keys[0]][0] as $outer_keys) {
            $go_on($outer_keys);
        }
    }

    /**
     * Leaves only the EXACT_KEYS innermost of $keys, remembering the others
     *
     * @param list<string> $keys
     * @return list<string>
     */
    private function shorten(array $keys): array
    {
        $count = count($keys);
        if ($count <= self::EXACT_KEYS
            || ($count === self::EXACT_KEYS + 1 && str_starts_with($keys[0] ?? '', self::OUTER_KEYS))
        ) {
            return $keys;
        }

        $outer_keys = $this->shorten(array_slice($keys, 0, -self::EXACT_KEYS));
        $keys = array_slice($keys, -self::EXACT_KEYS);
        $key = self::OUTER_KEYS . (self::hasUnknown($outer_keys) ? self::ANY_KEY : '') . implode("\1", $keys);
        $outer_key = implode("\1", $outer_keys);
        $this->outer_keys[$key] ??= [[], []];

        if (!isset($this->outer_keys[$key][0][$outer_key])) {
            $this->outer_keys[$key][0][$outer_key] = $outer_keys;
            foreach ($this->outer_keys[$key][1] as $go_on) {
                $go_on($outer_keys);
            }
        }

        return [$key, ...$keys];
    }

    /**
     * Whether one of $keys is ANY_KEY or SERIALIZED
     *
     * @param list<string> $keys
     * @psalm-pure
     */
    private static function hasUnknown(array $keys): bool
    {
        return in_array(self::ANY_KEY, $keys, true)
            || in_array(self::SERIALIZED, $keys, true)
            || str_starts_with($keys[0] ?? '', self::OUTER_KEYS . self::ANY_KEY);
    }

    private function visit(int $state): void
    {
        [$context, $id, $keys] = $this->states[$state];

        if ($id === $this->hash_id && $keys === [self::HASHED]) {
            $this->readHashed($state, $id);

            return;
        }

        [$base_id, $call] = TaintFlowGraph::splitSpecializedId($id);
        $is_param = self::isGiven($base_id);
        $place = $this->getPlace($id);

        // a property whose name isn't known: any of the object may come from it, or go there
        if (str_starts_with($id, '$object->$property from ')) {
            return;
        }

        // the string of an object of any class: those it may be are found from where it comes from (see read())
        if (preg_match('/^' . self::DISPATCH . '[^ ]+::__tostring(?: from |$)/i', $id) === 1) {
            return;
        }

        if ($state !== 0 && $place[1] !== null && !$this->isFollowedFrom($place[1])) {
            return;
        }

        $top = $keys[count($keys) - 1] ?? '';
        if (!$this->canHave($base_id, $place[0], $top)) {
            return;
        }

        // the key is computed from what the operator joins, as in readJoined()
        if ($keys === [] && ($place[0] === 'concat' || $place[0] === 'nondivop')) {
            $keys = [self::WHOLE];
        }

        // a source declared by an annotation
        $source = $this->sources[$id] ?? null;
        $source_location = $source === null ? null : $this->table->getLocation($source);
        if ($source !== null
            && $source_location !== null
            && ($this->table->getTaints($source) & TaintKind::HARDCODED_SECRET) !== 0
            && self::isWhole($keys)
        ) {
            $this->found[$id] ??= [$this->table->getLabel($source), $source_location, $state];
        }

        if (!$is_param && $this->code->isBuiltinFunction($base_id)) {
            $call_expr = $call === null ? null : $this->code->getCall($base_id, $call);
            if ($call_expr !== null) {
                $this->readCall($state, $call_expr, $keys);

                return;
            }
            if (self::isWhole($keys)) {
                return;
            }
        }

        $is_left = $is_param && $call === null && isset($this->contexts[$context][0][self::getFunction($id)]);
        $is_sent = str_ends_with($base_id, ' sent');
        if ($is_left && !$is_sent) {
            $this->leaveContext($context, $id, $state);

            return;
        }

        $is_unpacked = str_starts_with($id, 'unpacked-value from ')
            && str_starts_with($top, self::UNKNOWN_KEY . '|')
            && !ctype_digit(substr($top, 3, -1));

        foreach ($this->readNode($state, $id, $place, $keys, (array) ($this->origins[$id] ?? [])) as $origin_id) {
            $path = $this->edges[$origin_id][$id];
            if (self::isEscaped($path->removed_taints)) {
                continue;
            }
            // an array unpacked into another keeps its string keys
            $all_origin_keys = $is_unpacked && str_starts_with($path->type, 'arrayvalue-fetch')
                ? [[...array_slice($keys, 0, -1), substr($top, 2)]]
                : self::getAllKeysBefore($keys, $path->type);
            if ($all_origin_keys === []) {
                continue;
            }
            $origin_call = $this->getCallGiving($id, $place, $origin_id);
            if ($origin_call !== null) {
                foreach ($all_origin_keys as $origin_keys) {
                    $this->enterCall($state, $origin_id, $origin_call, $origin_keys);
                }
                continue;
            }
            // what a method inherits returns what the one it is inherited from does
            if ($context !== 0
                && isset($this->contexts[$context][0][$id])
                && $this->code->getFunction($id) === null
                && !self::isGiven($origin_id)
                && $this->isFunctionLike(self::getFunction($origin_id))
            ) {
                $this->contexts[$context][0][self::getFunction($origin_id)] = true;
            }
            $shared = $context !== 0 && ($this->isShared($origin_id) || $this->isShared($id));
            foreach ($all_origin_keys as $origin_keys) {
                $this->reach($shared ? 0 : $context, $origin_id, $origin_keys, $state);
            }
        }

        if ($is_sent && $this->generator_sends !== []) {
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

        if ($is_left) {
            $this->leaveContext($context, $id, $state);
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
     * Reads what the hash of the node $hash_id, at $state, is computed from, for a part of the key of a MAC
     */
    private function readHashed(int $state, string $hash_id): void
    {
        [, $file_path, $start, $end] = $this->getPlace($hash_id);
        $around = $file_path === null ? [] : $this->code->getNodesAround($file_path, $start, $end);
        $call = $around[count($around) - 1] ?? null;

        if ($file_path !== null && $call instanceof Expr\FuncCall) {
            $this->readCall($state, new WrittenExpr($call, $file_path, WrittenCode::getClass($around)), [self::PART]);
        }
    }

    /**
     * Whether what the node $base_id of label $label holds may have the innermost key $top, or be a string if it is '':
     * a string has no items, and a number, a boolean or null isn't one
     */
    private function canHave(string $base_id, string $label, string $top): bool
    {
        if ($top === self::WHOLE) {
            return true;
        }

        if ($top === self::PART || $top === self::HASHED) {
            $top = '';
        }

        $is_item = $top !== '' && $top !== self::SERIALIZED;

        if ($label === 'string-cast' || $label === 'concat') {
            return !$is_item;
        }

        [$can_have_items, $can_be_string] = $this->possible_values[$base_id]
            ??= $this->code->getPossibleValues($base_id, self::getFunction($base_id));

        return $is_item ? $can_have_items : $can_be_string;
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
        $keys = $this->shorten($keys);
        if (self::areOuterKeys($keys)) {
            $this->withOuterKeys(
                $keys,
                fn(array $outer_keys) => $this->enterCall($state, $base_id, $call, $outer_keys),
            );

            return;
        }

        $key = $base_id . "\0" . implode("\0", $keys);
        $context = $this->known_contexts[$key] ??= count($this->contexts);

        if ($context === count($this->contexts)) {
            $this->contexts[] = [[self::getFunction($base_id) => true], [], []];
        }

        $this->contexts[$context][1][] = [$call, $state];
        $this->reach($context, $base_id, $keys, -2);

        foreach ($this->contexts[$context][2] as [$param_id, $param_state]) {
            $this->leaveCall($param_id, $param_state, $call, $state);
        }
        foreach ($this->dispatched_defaults[$context] ?? [] as [$offset, $default_state]) {
            $this->readDispatchedDefault($offset, $default_state, $call);
        }
    }

    /** Goes on from the node $param_id of a parameter, at $state, to the arguments of the calls entering $context */
    private function leaveContext(int $context, string $param_id, int $state): void
    {
        $this->contexts[$context][2][] = [$param_id, $state];
        // the parameters of the methods inheriting this one
        foreach ((array) ($this->origins[$param_id] ?? []) as $origin_id) {
            if (self::isGiven($origin_id)
                && !self::isDispatch($origin_id)
                && !str_contains($origin_id, ' from ')
                && !str_contains($origin_id, TaintFlowGraph::SPECIALIZATION_SEPARATOR)
            ) {
                $this->contexts[$context][0][self::getFunction($origin_id)] = true;
                $this->reach($context, $origin_id, $this->states[$state][2], $state);
            }
        }
        foreach ($this->contexts[$context][1] as [$call, $caller_state]) {
            $this->leaveCall($param_id, $state, $call, $caller_state);
        }
    }

    /**
     * The call giving the node $id, at $place, what the function-like of the node $origin_id returns, or leaves in its
     * argument, null if $origin_id isn't such a node or if it isn't known: the function-likes that aren't specialized
     * give it to all their calls
     *
     * @param array{string, ?string, int, int} $place see getPlace()
     */
    private function getCallGiving(string $id, array $place, string $origin_id): ?string
    {
        if (str_contains($origin_id, ' from ')
            || str_contains($origin_id, TaintFlowGraph::SPECIALIZATION_SEPARATOR)
            || self::isGiven($origin_id)
        ) {
            return null;
        }

        $is_dispatch = self::isDispatch($origin_id);
        $function_id = self::getFunction($origin_id);
        if (!$is_dispatch && !$this->isFunctionLike($function_id)) {
            return null;
        }

        if (self::isDispatch($id) && !str_contains($id, ' from ')) {
            return $id;
        }

        $call = $id . "\0" . $origin_id;
        if (!isset($this->calls[$call])) {
            [, $file_path, $start, $end] = $place;
            $this->calls[$call] = $file_path === null
                ? []
                : $this->code->getCallsGiving(
                    $file_path,
                    $start,
                    $end,
                    $is_dispatch ? null : $function_id,
                    self::getOffset($origin_id),
                    !str_contains($id, ' from '),
                );
        }

        return $this->calls[$call] === [] ? null : $call;
    }

    /**
     * Whether $id is that of a function of the code or of a method, which a class may inherit
     */
    private function isFunctionLike(string $id): bool
    {
        return $this->code->getFunction($id) !== null || preg_match('/^[^ $#]+::[^ $#]+$/D', $id) === 1;
    }

    /**
     * Goes on from the node $param_id of a parameter to the argument of $call, or to the default value if the call
     * leaves it out
     */
    private function leaveCall(string $param_id, int $param_state, string $call, int $caller_state): void
    {
        [$context] = $this->states[$caller_state];
        $default_state = $this->states[$param_state][3];
        $arguments = $this->getArguments($param_id);

        if (self::isDispatch($call) && !isset($this->calls[$call])) {
            $this->reachDispatchedDefault($context, $param_id, $default_state);
            $dispatched = $arguments[$call] ?? [];
            $this->reachArguments($param_id, $param_state, $caller_state, $dispatched);

            return;
        }

        $specialized_ids = $this->specializations[$param_id] ?? [];
        if (isset($specialized_ids[$call])) {
            // the calls of the dispatch share its arguments: some may leave this one out
            $this->reachDispatchedDefault($context, $param_id, $default_state);
            $this->reach(
                $context,
                $specialized_ids[$call],
                $this->states[$param_state][2],
                $param_state,
                $caller_state,
            );

            return;
        }

        if (!isset($this->calls[$call])) {
            $written_call = $this->code->getSpecializedCall($call);
            if ($written_call === null) {
                $this->readDefault($default_state);

                return;
            }
            $this->calls[$call] = [$written_call];
        }

        $offset = self::getOffset($param_id);
        foreach ($this->calls[$call] as $written_call) {
            foreach (array_intersect_key($arguments, $written_call['places']) as $origin_ids) {
                $this->reachArguments($param_id, $param_state, $caller_state, $origin_ids);
            }
            foreach (array_intersect_key($specialized_ids, $written_call['keys']) as $specialized_id) {
                $this->reach($context, $specialized_id, $this->states[$param_state][2], $param_state, $caller_state);
            }
            if ($offset !== null && $this->isLeftOut($written_call, $offset, $default_state)) {
                $this->readDefault($default_state);
            }
        }
    }

    /**
     * The nodes with a path to that of a parameter, by the place they start at, or by the dispatch they are given to
     *
     * @return array<string, list<string>>
     */
    private function getArguments(string $param_id): array
    {
        if (!isset($this->arguments[$param_id])) {
            $this->arguments[$param_id] = [];
            foreach ((array) ($this->origins[$param_id] ?? []) as $origin_id) {
                if (self::isDispatch($origin_id)) {
                    $place = self::getFunction($origin_id);
                } else {
                    [, $file_path, $start] = $this->getPlace($origin_id);
                    $place = $file_path . ':' . $start;
                }
                $this->arguments[$param_id][$place][] = $origin_id;
            }
        }

        return $this->arguments[$param_id];
    }

    /**
     * Goes on from the node $param_id of a parameter to the nodes $origin_ids a call gives it
     *
     * @param list<string> $origin_ids
     */
    private function reachArguments(string $param_id, int $param_state, int $caller_state, array $origin_ids): void
    {
        foreach ($origin_ids as $origin_id) {
            $path = $this->edges[$origin_id][$param_id];
            if (self::isEscaped($path->removed_taints)) {
                continue;
            }
            foreach (self::getAllKeysBefore($this->states[$param_state][2], $path->type) as $keys) {
                $this->reach($this->states[$caller_state][0], $origin_id, $keys, $param_state, $caller_state);
            }
        }
    }

    /** Reads the default value of the parameter whose variable is at $state, if it has one */
    private function readDefault(int $state): void
    {
        if (isset($this->defaults[$state])) {
            $this->read($state, $this->defaults[$state], $this->states[$state][2]);
        }
    }

    /**
     * Whether $call leaves out the parameter at $offset, whose variable is at $state
     *
     * @param WrittenCall $call
     */
    private function isLeftOut(array $call, int $offset, int $state): bool
    {
        return isset($this->defaults[$state])
            && !$call['is_unpacked']
            && !isset($call['given'][$offset])
            && !isset($call['given'][substr($this->getPlace($this->states[$state][1])[0], 1)]);
    }

    /**
     * Remembers the default value of the parameter $param_id of a method called through the dispatch $context is of, if
     * the parameter, whose variable is at $state, has one, for the calls leaving it out
     */
    private function reachDispatchedDefault(int $context, string $param_id, int $state): void
    {
        $offset = self::getOffset($param_id);
        if ($offset === null
            || !isset($this->defaults[$state])
            || !self::isDispatch(array_key_first($this->contexts[$context][0]) ?? '')
        ) {
            return;
        }

        $this->dispatched_defaults[$context][] = [$offset, $state];
        foreach ($this->contexts[$context][1] as [$call]) {
            $this->readDispatchedDefault($offset, $state, $call);
        }
    }

    private function readDispatchedDefault(int $offset, int $state, string $call): void
    {
        foreach ($this->calls[$call] ?? [] as $written_call) {
            if ($this->isLeftOut($written_call, $offset, $state)) {
                $this->readDefault($state);
            }
        }
    }

    /**
     * Whether what has $keys is the value itself
     *
     * @param list<string> $keys
     * @psalm-pure
     */
    private static function isWhole(array $keys): bool
    {
        return $keys === [] || $keys === [self::WHOLE];
    }

    /**
     * The offset of the parameter the node $id is of, null if it isn't of one
     *
     * @psalm-pure
     */
    private static function getOffset(string $id): ?int
    {
        return preg_match('/#(\d+)/', $id, $matches) === 1 ? (int) $matches[1] - 1 : null;
    }

    /** @psalm-pure */
    private static function isDispatch(string $id): bool
    {
        return str_starts_with($id, self::DISPATCH);
    }

    /**
     * Whether what removes $removed_taints removes the taint: what the types remove, or a complement, isn't an escape
     * of it
     *
     * @psalm-pure
     */
    private static function isEscaped(int $removed_taints): bool
    {
        return $removed_taints > 0 && ($removed_taints & TaintKind::HARDCODED_SECRET) !== 0;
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

        // the body of a method analyzed for a class inheriting it
        $id = preg_replace('/ for [^ ]+(?= out$|$)/D', '', $id) ?? $id;

        if (preg_match('/^(.+) sent$/D', $id, $matches) === 1) {
            return $matches[1];
        }

        $pos = strpos($id, '#');
        if ($pos === false) {
            return $id;
        }
        if (preg_match('/^(?:specialized )?(dispatch of [^#]+)#/', $id, $matches) === 1) {
            return $matches[1];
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
     * What getKeysBefore() returns for a path of type $path_type, or for each of the keys it may fetch if it is known
     * to fetch one of a few
     *
     * @param list<string> $keys
     * @return list<list<string>>
     * @psalm-pure
     */
    private static function getAllKeysBefore(array $keys, string $path_type): array
    {
        $prefix = 'arrayvalue-fetch-';
        $fetched_keys = str_starts_with($path_type, $prefix)
            ? DataFlowGraph::getFetchedKeys(substr($path_type, strlen($prefix)))
            : [];

        if (count($fetched_keys) < 2) {
            $keys_before = self::getKeysBefore($keys, $path_type);

            return $keys_before === null ? [] : [$keys_before];
        }

        $all_keys = [];
        foreach ($fetched_keys as $fetched_key) {
            $keys_before = self::getKeysBefore($keys, $prefix . $fetched_key);
            if ($keys_before !== null) {
                $all_keys[] = $keys_before;
            }
        }

        return $all_keys;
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

        if (str_starts_with($path_type, DataFlowGraph::OVERWRITE_PREFIX)) {
            return $top === substr($path_type, strlen(DataFlowGraph::OVERWRITE_PREFIX)) ? null : $keys;
        }

        if ($path_type === DataFlowGraph::UNSERIALIZATION_PATH_TYPE
            || $path_type === DataFlowGraph::TEXT_UNSERIALIZATION_PATH_TYPE
        ) {
            if (self::hasUnknown($keys)) {
                return null;
            }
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
                if (str_starts_with($top, self::UNKNOWN_KEY) || in_array($top, self::NO_KEYS, true)) {
                    return null;
                }
                $keys[] = self::UNKNOWN_KEY . $key . '|' . $top;
            } elseif ($top !== substr($key, 1)) {
                return null;
            }
        } elseif (str_starts_with($path_type, 'arrayvalue-fetch')) {
            $key = substr($path_type, strlen('arrayvalue-fetch'));
            if ($top !== null && str_starts_with($top, self::UNKNOWN_KEY)) {
                // only the same loop has the item under the key
                if ($key === '' || $key[0] !== '@' || !str_starts_with($top, self::UNKNOWN_KEY . $key . '|')) {
                    return null;
                }
                array_pop($keys);
                $keys[] = substr($top, strlen($key) + 2);
            } elseif ($key !== '' && $key[0] === '-' && DataFlowGraph::isKnownExactly(substr($key, 1))) {
                $keys[] = substr($key, 1);
            } else {
                return self::withAnyKey($keys);
            }
        } elseif (str_starts_with($path_type, 'property-fetch-')) {
            $keys[] = self::PROPERTY . substr($path_type, strlen('property-fetch-'));
        } elseif (str_starts_with($path_type, 'property-assignment-')) {
            if ($top !== self::PROPERTY . substr($path_type, strlen('property-assignment-'))) {
                return null;
            }
            array_pop($keys);
        }

        return $keys;
    }

    /**
     * The keys of what is fetched under a key that isn't known, null if it isn't searched: what the array holds is only
     * reported if it is all written in the code, which no array of arrays of unknown keys or decoded string is in
     * practice, while any array of a code base may flow there
     *
     * @param list<string> $keys
     * @return list<string>|null
     * @psalm-pure
     */
    private static function withAnyKey(array $keys): ?array
    {
        return self::hasUnknown($keys) ? null : [...$keys, self::ANY_KEY];
    }

    /**
     * The label of the node $id, its file and its offsets there
     *
     * @return array{string, ?string, int, int}
     */
    private function getPlace(string $id): array
    {
        $specialized_ids = $this->specializations[$id] ?? [];
        $row = $this->nodes[$id] ?? ($specialized_ids === [] ? null : $this->nodes[min($specialized_ids)] ?? null);
        $file_path = $row === null ? null : $this->table->getFilePath($row);

        if ($row !== null && $file_path !== null) {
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
            $function_id = DataFlowNode::getMethodOfBody($id);
            $declaring_id = $this->code->getDeclaringId($function_id);
            if (self::isEscaped($this->code->getFunction($declaring_id)->removed_taints ?? 0)) {
                return [];
            }

            // what an inherited method returns is read at the node of the one it is inherited from
            if ($declaring_id !== $function_id) {
                foreach ($origins as $origin_id) {
                    if (DataFlowNode::getMethodOfBody($origin_id) === $declaring_id) {
                        return $origins;
                    }
                }
            }

            foreach ($this->code->getReturned($file_path, $around) as $returned) {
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

        if (!$node instanceof Expr || $node->getStartFilePos() !== $start || $node->getEndFilePos() !== $end) {
            return $origins;
        }

        $value = new WrittenExpr($node, $file_path, $class);

        // the arrays a call of array_map() gives the callable the values of
        if ($label === 'array_map arguments') {
            $offset = $this->getGivenOffset($state) ?? 0;
            $argument = $node instanceof Expr\FuncCall ? $node->getRawArgs()[$offset] ?? null : null;
            if ($argument instanceof Node\Arg && !$argument->unpack) {
                $this->readAnyItem($state, $value->with($argument->value), $keys);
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
            if ($parent instanceof Expr\AssignOp\Concat && $keys === [self::PART]) {
                $this->readParts($state, WrittenCode::getJoinedParts($value->with($parent->expr)));

                return $origins;
            }

            return $parent instanceof Expr\AssignOp\Concat && $this->code->isWritten($value->with($parent->expr))
                ? $origins
                : [];
        }

        if ($parent instanceof Node\StaticVar && $parent->default !== null) {
            $this->read($state, $value->with($parent->default), $keys);

            return $origins;
        }

        if ($parent instanceof Stmt\Foreach_ && $parent->valueVar === $node) {
            $this->readAnyItem($state, $value->with($parent->expr), $keys);

            return $origins;
        }

        if ($parent instanceof Node\ArrayItem && $parent->value === $node) {
            $this->readDestructured($state, $around, $value, $keys);

            return $origins;
        }

        // the parts of a string joined into another are read with those of the other, which says what follows them
        if ($keys === [self::PART]
            && $parent instanceof Expr\BinaryOp\Concat
            && ($node instanceof Expr\BinaryOp\Concat || $node instanceof Scalar\InterpolatedString)
        ) {
            return $origins;
        }

        return $this->read($state, $value, $keys) ? $origins : [];
    }

    /**
     * The index in the array unpacked into the arguments of a call of the one given to the parameter $state leads to
     *
     * @param list<Node> $around
     * @psalm-capabilities read-props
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
     *
     * @psalm-capabilities read-props
     */
    private function getGivenOffset(int $state): ?int
    {
        $next = $this->states[$state][3];

        return $next < 0 ? null : self::getOffset($this->states[$next][1]);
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
                $this->readAnyItem($state, $value->with($parent->expr), $keys);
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
        // the hash is searched on the paths to its comparison only
        if ($keys === [self::HASHED]) {
            return true;
        }

        if (self::areOuterKeys($keys)) {
            $this->withOuterKeys($keys, fn(array $outer_keys): bool => $this->read($state, $value, $outer_keys));

            return true;
        }

        // the key itself, nothing joined with it or computed from it, is written in a file the taint analysis ignores
        $literal = $keys === [] ? $this->resolve($value) : null;
        if ($literal?->expr instanceof Scalar\String_
            && !$this->codebase->config->trackTaintsInPath($literal->file_path)
        ) {
            return false;
        }

        $expr = $value->expr;
        $is_whole = self::isWhole($keys);
        $is_part = $keys === [self::PART];

        if ($expr instanceof Scalar\String_) {
            $this->readString($state, $value, $expr, $is_whole, $is_part && self::isPart($expr->value, false));

            return false;
        }

        if ($expr instanceof Scalar\InterpolatedString || $expr instanceof Expr\BinaryOp\Concat) {
            if ($is_part) {
                $this->readParts($state, WrittenCode::getJoinedParts($value));

                return true;
            }

            return $is_whole && $this->readJoined($state, $value, WrittenCode::getJoinedParts($value));
        }

        $results = match (true) {
            $expr instanceof Expr\Cast,
            $expr instanceof Expr\ErrorSuppress,
            $expr instanceof Expr\Assign => [$expr->expr],
            $expr instanceof Expr\Ternary => [$expr->if ?? $expr->cond, $expr->else],
            $expr instanceof Expr\BinaryOp\Coalesce => [$expr->left, $expr->right],
            $expr instanceof Expr\Match_ => array_map(static fn(Node\MatchArm $arm): Expr => $arm->body, $expr->arms),
            default => null,
        };
        if ($results !== null) {
            foreach ($results as $result) {
                $this->read($state, $value->with($result), $keys);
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
                $key = $this->code->getKey($value->with($expr->dim));
                if ($key === null) {
                    $this->readAnyItem($state, $value->with($expr->var), $keys);
                } else {
                    $this->read($state, $value->with($expr->var), [...$keys, $key]);
                }
            }

            return true;
        }

        if ($expr instanceof Expr\New_) {
            $method_id = $is_whole ? $this->code->getStringConversion($value, $expr) : null;
            if ($method_id !== null) {
                $this->reach(0, $method_id, $keys, $state);
            }

            return true;
        }

        if ($expr instanceof Expr\FuncCall) {
            if ($this->code->getBuiltinFunction($expr) !== null) {
                $this->reachSourcesAt($state, $value, $keys);
                $this->readCall($state, $value, $keys);

                return false;
            }

            // a call returning only literals has no path to what takes it
            $function_id = $this->code->getDeclaredFunction($expr);
            if ($function_id !== null) {
                $this->enterCall($state, $function_id, $this->getSpecializationKey($state, $value), $keys);
            }

            return true;
        }

        $constant = $this->code->getConstant($value);

        return $constant === null || ($this->code->read(
            $constant,
            fn(WrittenExpr $constant_value): bool => $this->read($state, $constant_value, $keys),
        ) ?? true);
    }

    /** What the constant or the array item $value is, itself if it is anything else or isn't known */
    private function resolve(WrittenExpr $value): WrittenExpr
    {
        $constant = $this->code->getConstant($value);
        if ($constant !== null) {
            return $this->code->read($constant, $this->resolve(...)) ?? $value;
        }

        $expr = $value->expr;
        if (!$expr instanceof Expr\ArrayDimFetch || $expr->dim === null) {
            return $value;
        }

        $key = $this->code->getKey($value->with($expr->dim));
        $array = $this->resolve($value->with($expr->var));
        $item = $key !== null && $array->expr instanceof Expr\Array_
            ? $this->getItem($array, $array->expr, $key)
            : null;

        return $item === null || $item->unpack ? $value : $this->resolve($array->with($item->value));
    }

    /**
     * Goes to the sources a plugin added for the call $value (see Codebase::addTaintSource()): readCall() only goes on
     * to its arguments
     *
     * @param list<string> $keys
     */
    private function reachSourcesAt(int $state, WrittenExpr $value, array $keys): void
    {
        if ($this->sources_by_place === null) {
            $this->sources_by_place = [];
            foreach ($this->sources as $id => $source) {
                $location = ($this->table->getTaints($source) & TaintKind::HARDCODED_SECRET) === 0
                    ? null
                    : $this->table->getLocation($source);
                if ($location !== null) {
                    $place = $location->file_path . ':' . $location->raw_file_start . '-' . $location->raw_file_end;
                    $this->sources_by_place[$place][] = $id;
                }
            }
        }

        $place = $value->file_path . ':' . $value->expr->getStartFilePos() . '-' . $value->expr->getEndFilePos();
        foreach ($this->sources_by_place[$place] ?? [] as $id) {
            $this->reach($this->states[$state][0], $id, $keys, $state);
        }
    }

    private function readString(
        int $state,
        WrittenExpr $value,
        Scalar\String_ $string,
        bool $is_whole,
        bool $is_part,
    ): void {
        if (($is_whole && $string->value !== '' && !str_starts_with($string->value, self::FILE_SCHEME)) || $is_part) {
            $this->addFound($state, $value, "'" . mb_strimwidth($string->value, 0, 32, '...') . "'");
        } else {
            $this->read_literals++;
        }
    }

    /**
     * Reads the parts of a string joined from $parts, each of which may be a part of a key (see isPart())
     *
     * @param list<WrittenExpr> $parts
     */
    private function readParts(int $state, array $parts): void
    {
        $last = count($parts) - 1;
        foreach ($parts as $offset => $part) {
            if ($part->expr instanceof Scalar\String_) {
                // the parts in between are followed by the values joined with them
                $this->readString($state, $part, $part->expr, false, self::isPart($part->expr->value, $offset < $last));
            } else {
                $this->read($state, $part, [self::PART]);
            }
        }
    }

    /**
     * Whether a string has the letters or digits of a part of a key (see MIN_PART_LETTERS), without the specifiers of
     * a format and the labels of the values put at them, or after the string if $is_followed (see FIELD_LABEL)
     *
     * @psalm-pure
     */
    private static function isPart(string $value, bool $is_followed): bool
    {
        $value = (string) preg_replace_callback(
            '/' . self::FIELD_LABEL . '(?=' . self::FORMAT_SPECIFIER . ($is_followed ? '|\z' : '') . ')/u',
            static function (array $matches): string {
                $label = $matches[0] ?? '';

                return preg_match(self::BASE64_KEY_END, $label) === 1 ? $label : '';
            },
            $value,
        );

        $value = (string) preg_replace('/' . self::FORMAT_SPECIFIER . '/', '', $value);

        return preg_match_all('/[\p{L}\p{N}]/u', $value) >= self::MIN_PART_LETTERS;
    }

    /**
     * Reads what $array holds under a key that isn't known
     *
     * @param list<string> $keys
     */
    private function readAnyItem(int $state, WrittenExpr $array, array $keys): void
    {
        $root = $array->expr;
        while ($root instanceof Expr\ArrayDimFetch) {
            $root = $root->var;
        }
        // an array written there is read without searching any other node
        $keys = $this->code->isWritten($array->with($root)) ? [...$keys, self::ANY_KEY] : self::withAnyKey($keys);

        if ($keys !== null) {
            $this->read($state, $array, $keys);
        }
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
            $values = $this->getWrittenValues($value, array_reverse($keys));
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
     * The values an array has under $keys in each of its items, the items themselves if there are none, if they are all
     * written in the code
     *
     * @param list<string> $keys
     * @return list<WrittenExpr>|null
     */
    private function getWrittenValues(WrittenExpr $value, array $keys): ?array
    {
        $constant = $this->code->getConstant($value);
        if ($constant !== null) {
            return $this->code->read(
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
            foreach ($keys as $i => $key) {
                if ($key === self::WHOLE || str_starts_with($key, self::OUTER_KEYS)) {
                    continue;
                }
                if ($key === self::ANY_KEY) {
                    $nested_values = $this->getWrittenValues($item_value, array_slice($keys, $i + 1));
                    if ($nested_values === null) {
                        return null;
                    }
                    $values = [...$values, ...$nested_values];
                    continue 2;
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
        $is_whole = self::isWhole($keys);
        $is_part = $keys === [self::PART];
        $args = $call->getArgs();

        [$flows, $params] = $this->getFlows($function_id);

        if ($is_whole && !$this->code->isComputed($function_id)) {
            return;
        }

        $context = $this->states[$state][0];
        $specialization_key = $this->getSpecializationKey($state, $value);
        $others = [];
        $written = [];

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
            $argument = $value->with($arg->value);

            if (!$is_whole) {
                if ($flow === null) {
                    continue;
                }
                if ($is_part) {
                    if ((self::MAC_DATA_PARAMS[$function_id] ?? null) === $offset) {
                        continue;
                    }
                    // a string written in the code has no node, nor has one interpolated into another
                    $this->read($state, $argument, $keys);
                    if ($this->code->isWritten($argument)) {
                        continue;
                    }
                }
                $others[] = [$offset, $flow];
                continue;
            }

            $sinks = InternalCallMapHandler::getParamTaintSinks($function_id, $offset) & TaintKind::HARDCODED_SECRET;
            if ($flow === null && $sinks === 0) {
                continue;
            }
            if ($this->code->isWritten($argument)) {
                if ($flow !== null) {
                    $written[] = $argument;
                }
            } elseif ($sinks !== 0) {
                // a key derived from another
                return;
            } else {
                $others[] = [$offset, $flow];
            }
        }

        // how many times or where a string written in the code is repeated or cut doesn't make it a secret
        if ($is_whole && $others === [] && ($written !== [] || $this->code->isWritten($value))) {
            $this->readWritten($state, $value, $written);

            return;
        }

        if ($is_whole && count($others) > 1) {
            return;
        }

        // an item may be computed from several arguments too, e.g. by str_replace()
        if ($is_whole || (count($flows) > 1 && str_starts_with($keys[0] ?? '', "'"))) {
            $keys = [self::WHOLE, ...($is_whole ? [] : $keys)];
        }

        foreach ($others as [$offset, $flow]) {
            foreach (explode('|', $flow) as $steps) {
                $id = $function_id . '#' . ($offset + 1) . TaintFlowGraph::SPECIALIZATION_SEPARATOR
                    . $specialization_key;
                $this->reachThrough($context, $id, $keys, explode('+', $steps), $state);
            }
        }
    }

    /**
     * Goes on to the node $id through paths of the types $path_types, the last one the nearest to the sink
     *
     * @param list<string> $keys
     * @param list<string> $path_types
     */
    private function reachThrough(int $context, string $id, array $keys, array $path_types, int $next): void
    {
        $path_type = array_pop($path_types);

        if ($path_type === null) {
            $this->reach($context, $id, $keys, $next);
        } elseif (self::areOuterKeys($keys)) {
            $path_types[] = $path_type;
            $this->withOuterKeys(
                $keys,
                fn(array $outer_keys) => $this->reachThrough($context, $id, $outer_keys, $path_types, $next),
            );
        } else {
            $origin_keys = self::getKeysBefore($keys, $path_type);
            if ($origin_keys !== null) {
                $this->reachThrough($context, $id, $origin_keys, $path_types, $next);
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
        $storage = $this->codebase->functions->getAllStubbedFunctions()[$function_id] ?? null;
        if ($storage !== null) {
            return [$storage->return_source_params, $storage->params];
        }

        $params = InternalCallMapHandler::getCallablesFromCallMap($function_id)[0]->params ?? [];

        return [InternalCallMapHandler::getReturnTaintFlows($function_id, $params), $params];
    }

    /**
     * The key of the call $call, read at $state (see DataFlowNode::getSpecializationKey()): in a body analyzed for
     * each class using a trait or inheriting it, the one of the call in the body $state is in. The value of a constant
     * define() declares, which has no class, isn't in that body.
     */
    private function getSpecializationKey(int $state, WrittenExpr $call): string
    {
        return strtolower($this->codebase->config->shortenFileName($call->file_path))
            . ':' . $call->expr->getStartFilePos()
            . ($call->class === null ? '' : DataFlowNode::getLocationSuffix($this->states[$state][1]));
    }

    private function addFound(int $state, WrittenExpr $value, string $label): void
    {
        $this->read_literals++;
        $id = $value->file_path . ':' . $value->expr->getStartFilePos() . '-' . $value->expr->getEndFilePos();
        $this->found[$id] ??= [$label, $this->code->getLocation($value), $state];
    }
}
