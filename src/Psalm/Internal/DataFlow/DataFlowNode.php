<?php

declare(strict_types=1);

namespace Psalm\Internal\DataFlow;

use InvalidArgumentException;
use Override;
use Psalm\CodeLocation;
use Psalm\Internal\Codebase\Functions;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Stringable;

use function array_any;
use function count;
use function hash;
use function ltrim;
use function max;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strspn;
use function strtolower;
use function substr;
use function substr_compare;

/**
 * A node in the data-flow / taint graph.
 *
 * INVARIANT: a node's {@see self::$code_location} MUST be a pure function of its {@see self::$id}
 * -- every node created with a given id anywhere, in any (forked) analysis process, must carry the
 * same location. The forked-worker graphs are merged in a non-deterministic order, so if two
 * workers gave the same id two different locations the surviving one -- and therefore the location
 * a taint issue is reported at -- would depend on scheduling, and findings would differ between
 * otherwise identical runs.
 *
 * This is enforced structurally: the constructor is private, so a location can only reach a node
 * through one of the factories below, and each derives it deterministically from the node's
 * identity -- from the entity's {@see FunctionLikeStorage} (methods/functions), from a location
 * that is itself encoded into the id (assignments, taint sinks, specialized callables), or not at
 * all (null). Nodes produced while resolving the graph ({@see self::withSpecialization()},
 * {@see self::withFlow()}) copy the location from an existing node and can never introduce a new
 * one. There is therefore no code path -- internal or in a plugin -- that can attach a location a
 * caller chose independently of the id. Keep it that way: never add a factory that accepts a raw
 * CodeLocation which is not also folded into the id.
 *
 * @psalm-consistent-constructor
 * @internal
 * @psalm-external-mutation-free
 * @psalm-type CallableKind = 'builtin'|'inherited-method'|'magic-method'|'dynamic-function-call'|'dynamic-instantiation'|'dynamic-method-call'|'callable-object'
 */
final class DataFlowNode implements Stringable
{
    /**
     * The id of the node of getForVariableUse()
     */
    public const VARIABLE_USE = 'variable-use';

    /**
     * The id of the node of getForClosureUse()
     */
    public const CLOSURE_USE = 'closure-use';

    /**
     * The label of what the call of a closure gives, when the analysis doesn't know which closure it calls
     */
    public const CLOSURE_RESULT = 'closure result';

    /**
     * The prefix of the ids of the nodes of getForNarrowingToScalar()
     */
    private const NARROWED_TO_SCALAR = 'narrowed to a scalar: ';

    /**
     * The prefix of the ids of the nodes of getForKeyRemoval()
     */
    private const KEY_REMOVED = 'key removed: ';

    /**
     * The prefix of the ids of the nodes of getForNarrowingAway(), followed by the taints they don't take
     */
    private const NARROWED_AWAY = 'narrowed away from taints ';

    /**
     * The prefix of the ids of the nodes of getForNarrowingToObject()
     */
    private const NARROWED_TO_OBJECT = 'narrowed to an object: ';

    /**
     * The suffix of the ids of the nodes of getForObjectArguments()
     */
    private const OBJECT_ARGUMENTS = ' given objects';

    /**
     * The suffix of the ids of the nodes of getForVariadicArguments()
     */
    private const VARIADIC_ARGUMENTS = ' variadic';

    /**
     * The prefix of the ids of the nodes of getForStackTrace()
     */
    private const STACK_TRACE = 'stack trace of ';

    /**
     * The start of the suffixes of getTraitUserSuffix()
     */
    private const TRAIT_USER = ' used by ';

    /**
     * @psalm-mutation-free
     */
    private function __construct(
        public readonly string $id,
        public readonly ?string $unspecialized_id,
        public readonly ?string $specialization_key,
        public readonly string $label,
        public readonly ?CodeLocation $code_location = null,
        public readonly int $taints = 0,
        public readonly ?self $taintSource = null,
        /** @var list<string> */
        public readonly array $path_types = [],
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    private function __clone()
    {
    }

    /**
     * Taint analysis of the body of an inherited method for a class inheriting it (see InheritedMethodTaints): the
     * suffix of the ids of its nodes, null elsewhere
     */
    public static ?string $body_suffix = null;

    /**
     * Taint analysis of a body analyzed for several classes, that of an inherited method or of a trait (see
     * InheritedMethodTaints): the suffix of the ids of the nodes at its locations, empty elsewhere
     */
    public static string $location_suffix = '';

    /**
     * Method id (lowercase) => the suffix of the ids of the nodes of its parameters and return value: those of
     * its body analyzed for a class inheriting it (see InheritedMethodTaints)
     *
     * @var array<lowercase-string, string>
     */
    public static array $method_suffixes = [];

    /**
     * @psalm-pure
     */
    private static function make(
        string $id,
        string $label,
        ?CodeLocation $code_location,
        ?string $specialization_key = null,
        int $taints = 0,
    ): self {
        if ($specialization_key === null) {
            $unspecialized_id = null;
        } else {
            $unspecialized_id = $id;
            $id .= TaintFlowGraph::SPECIALIZATION_SEPARATOR . $specialization_key;
        }
        return new self(
            $id,
            $unspecialized_id,
            $specialization_key,
            $label,
            $code_location,
            $taints,
        );
    }

    /**
     * The key identifying a call site among the specializations of a callee's taint nodes.
     *
     * @psalm-pure
     */
    public static function getSpecializationKey(CodeLocation $specialization_location): string
    {
        return strtolower($specialization_location->file_name) . ':' . $specialization_location->raw_file_start
            . self::$location_suffix;
    }

    /**
     * @psalm-pure
     */
    public static function getForPropertyFetch(string $property_id): self
    {
        return self::make($property_id, $property_id, null);
    }

    /**
     * The values a property gets through its class (as opposed to the node of the property, which also gets those
     * set through the subclasses), which the objects of its subclasses may have too.
     *
     * @psalm-pure
     */
    public static function getForInheritedProperty(string $property_id): self
    {
        return self::make($property_id . ' inherited', $property_id, null);
    }

    /**
     * The id of the function-like of $storage in data-flow and mutation-level nodes: a file-local user-declared free
     * function includes a hash of its declaring file so that same-name functions in separate files do not share nodes.
     *
     * @return lowercase-string
     * @psalm-mutation-free
     */
    public static function getFunctionLikeId(string $cased_method_id, FunctionLikeStorage $storage): string
    {
        if ($storage instanceof FunctionStorage
            && !$storage->builtin
            && $storage->cased_name !== null
            && $storage->location !== null
        ) {
            /** @psalm-suppress ImpureMethodCall global function table is fixed after scanning */
            if (!Functions::isGlobalFunction($storage->cased_name)) {
                return strtolower($storage->cased_name . '@' . hash('xxh3', strtolower($storage->location->file_path)));
            }
        }

        return strtolower($cased_method_id);
    }

    /**
     * What the static variable $var_id of the function-like $function_id holds, for all its calls as a static
     * property's: what one call leaves in it, the next ones read.
     *
     * @psalm-mutation-free
     */
    public static function getForStaticVariable(
        string $function_id,
        string $var_id,
        FunctionLikeStorage $storage,
    ): self {
        $id = self::getFunctionLikeId($function_id, $storage) . ' static ' . $var_id;

        return self::make($id, $function_id . ' static ' . $var_id, null);
    }

    /**
     * What the virtual calls of a method on a class give a parameter of it, which goes to the parameter of the
     * overrides of the classes extending it: shared by all those calls, so it has no location.
     *
     * An override binds a named argument by its name (case-sensitive), unless the positional arguments before it
     * (null: unknown) filled that parameter: those calls have a node per binding. So do the calls with an argument
     * that may be any following parameter.
     *
     * @psalm-pure
     */
    public static function getForDispatch(
        string $cased_method_id,
        int $argument_offset,
        ?string $argument_name = null,
        bool $any_following = false,
        ?int $positional_arguments = null,
    ): self {
        $label = 'dispatch of ' . $cased_method_id . '#' . ($argument_offset + 1);
        $binding = '';

        if ($argument_name !== null) {
            $binding = ' (' . $argument_name . ': after ' . ($positional_arguments ?? 'unpack') . ')';
        } elseif ($any_following) {
            $binding = ' (...)';
        }

        return self::make(strtolower($label) . $binding, $label . $binding, null);
    }

    /**
     * Whether $id is the id of the node of a property (see getForPropertyFetch() and getForInheritedProperty()), which
     * the objects of its class share, or of a global variable (see getForGlobalVariable() and getForGlobals())
     *
     * @psalm-pure
     */
    public static function isPropertyOrGlobal(string $id): bool
    {
        if (str_contains($id, ' from ') || str_contains($id, TaintFlowGraph::SPECIALIZATION_SEPARATOR)) {
            return false;
        }

        return $id === '$GLOBALS'
            || str_starts_with($id, '$GLOBALS[')
            || preg_match('/^[^ ]+::\$[^ ]+(?: inherited)?$/D', $id) === 1;
    }

    /**
     * What the global variable $name holds, for the whole program as a static property's: what any function-like
     * writes to it through `global` or $GLOBALS, any other may read. A null $name stands for the globals written by
     * a name not known statically, which may be any of them.
     *
     * @psalm-pure
     */
    public static function getForGlobalVariable(?string $name): self
    {
        $id = $name === null ? '$GLOBALS[]' : '$GLOBALS[\'' . $name . '\']';

        return self::make($id, $id, null);
    }

    /**
     * $GLOBALS as a whole, with all the global variables (see getForGlobalVariable()) under their names.
     *
     * @psalm-pure
     */
    public static function getForGlobals(): self
    {
        return self::make('$GLOBALS', '$GLOBALS', null);
    }

    /**
     * What the program stores in $_SESSION, under its keys, which the requests reading the session back get
     *
     * @psalm-pure
     */
    public static function getForSession(): self
    {
        return self::make('$_SESSION', '$_SESSION', null);
    }

    /**
     * Builds a node carrying a taint bitmask at a location. Whether it behaves as a
     * source or a sink depends on whether the caller passes it to
     * {@see TaintFlowGraph::addSource()} or {@see TaintFlowGraph::addSink()}.
     *
     * @psalm-pure
     */
    public static function getForTaint(
        string $taint_id,
        CodeLocation $code_location,
        int $taints,
    ): self {
        // A taint source/sink is identified by *where* it occurs, so its location doubles as the
        // specialization key and is thereby folded into the id: id -> location is a pure function
        // (see the class invariant). There is deliberately no independent location parameter -- a
        // caller cannot give the same id two different locations. The key includes the end, as an expression and
        // one nested in it (`$a->b()` in `$a->b()->c()`) can start at the same offset.
        $specialization_key = self::getSpecializationKey($code_location) . '-' . $code_location->raw_file_end;

        return self::make($taint_id, $taint_id, $code_location, $specialization_key, $taints);
    }

    /**
     * The sink of what the stack traces of the calls of a function-like print of its parameter at $offset, declared at
     * $location, which isn't marked `#[\SensitiveParameter]`
     *
     * @psalm-pure
     */
    public static function getForStackTrace(
        string $cased_function_id,
        int $offset,
        CodeLocation $location,
        int $taints,
    ): self {
        return self::getForTaint(self::STACK_TRACE . $cased_function_id . '#' . ($offset + 1), $location, $taints);
    }

    /**
     * Whether $id is the id of a node of getForStackTrace()
     *
     * @psalm-pure
     */
    public static function isStackTrace(string $id): bool
    {
        return str_starts_with($id, self::STACK_TRACE);
    }

    /**
     * @psalm-pure
     * @param CallableKind $kind
     *
     * Unlike {@see self::getForMethodArgument()}, a callable node has no {@see FunctionLikeStorage}
     * to derive a canonical location from (it stands for a builtin/magic/callable-object/dynamic
     * call). Its only well-defined location is therefore its specialization (the callsite), which is
     * already baked into the node id via $specialization_location. Passing an independent
     * $code_location here used to allow the *same* (unspecialized) node id to be created with a
     * different callsite location in each analysis process; whichever forked worker registered the
     * id first then won the merge non-deterministically, so taint findings shifted between runs. The
     * location is now always derived from $specialization_location, keeping id -> location a pure
     * function. If you have a real storage and want a definition location, use
     * {@see self::getForMethodArgument()} / {@see self::getForMethodReturn()} instead.
     */
    public static function getForCallableArg(
        string $kind,
        string $cased_function_id,
        int $argument_offset,
        ?CodeLocation $specialization_location = null,
        int $taints = 0,
    ): self {
        $arg_id = strtolower($cased_function_id) . '#' . ($argument_offset + 1);

        $label = $kind . ' ' . $cased_function_id . '#' . ($argument_offset + 1);

        $specialization_key = $specialization_location
            ? self::getSpecializationKey($specialization_location)
            : null;

        return self::make($arg_id, $label, $specialization_location, $specialization_key, $taints);
    }

    /**
     * The return node of a builtin function or method.
     *
     * @psalm-pure
     *
     * See {@see self::getForCallableArg()} for why the node location is derived from
     * $specialization_location rather than accepted as an independent argument.
     */
    public static function getForCallableReturn(
        string $cased_function_id,
        ?CodeLocation $specialization_location = null,
    ): self {
        return self::make(
            strtolower($cased_function_id),
            'builtin ' . $cased_function_id,
            $specialization_location,
            $specialization_location ? self::getSpecializationKey($specialization_location) : null,
        );
    }

    /**
     * @psalm-mutation-free
     *
     * The argument node's sink taints are derived from the parameter's storage rather than passed by
     * the caller: the node id is shared across every call site, so a caller-supplied value made the
     * same id carry the parameter's sinks at one site and none at another, and which survived the
     * multi-process graph merge was non-deterministic. Deriving from storage keeps id -> taints a
     * pure function.
     */
    public static function getForMethodArgument(
        string $cased_method_id,
        int $argument_offset,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location = null,
    ): self {
        $method_id = self::getFunctionLikeId($cased_method_id, $storage);
        $arg_id = $method_id . '#' . ($argument_offset + 1) . (self::$method_suffixes[$method_id] ?? '');

        $label = $cased_method_id . '#' . ($argument_offset + 1);

        $specialization_key = $specialization_location
            ? self::getSpecializationKey($specialization_location)
            : null;

        $param = self::getParameter($storage, $argument_offset);

        return self::make(
            $arg_id,
            $label,
            $param?->signature_type_location ?: $param?->type_location ?: $param?->location,
            $specialization_key,
            $param->sinks ?? 0,
        );
    }

    /**
     * The id of the function-like the node of id $id (see getForMethodArgument()) is an argument of, with the suffix
     * of a body analyzed for an inheriting class (see getMethodOfBody()), null if it is another node
     *
     * @psalm-pure
     */
    public static function getFunctionLikeOfArgument(string $id): ?string
    {
        foreach ([self::OBJECT_ARGUMENTS, self::VARIADIC_ARGUMENTS] as $suffix) {
            if (str_ends_with($id, $suffix)) {
                $id = substr($id, 0, -strlen($suffix));
            }
        }

        $pos = strrpos($id, '#');
        $offset_length = $pos === false ? 0 : strspn($id, '0123456789', $pos + 1);

        return $pos === false || $offset_length === 0
            ? null
            : substr($id, 0, $pos) . substr($id, $pos + 1 + $offset_length);
    }

    /**
     * Whether the node of the unspecialized id $id is one of what a call gives the body of a function-like: an argument
     * (see getForMethodArgument()), or what a callable passed returns (see getForCallableParamReturn())
     *
     * @psalm-pure
     */
    public static function isGivenToBody(string $id): bool
    {
        // not what the body gives a callable: `f#1 call#1`
        return preg_match(
            '/(?<! call)#\d+(?: call|(?: for [^ ]+)?(?:' . self::VARIADIC_ARGUMENTS . ')?(?:'
                . self::OBJECT_ARGUMENTS . ')?)$/D',
            $id,
        ) === 1;
    }

    /**
     * The id of the function-like $function_id, without the suffix of a body analyzed for an inheriting class (see
     * $method_suffixes): `a::m for B` => `a::m`
     *
     * @psalm-pure
     */
    public static function getMethodOfBody(string $function_id): string
    {
        return preg_match('/^([^ ]+::[^ ]+) for [^ ]+$/D', $function_id, $matches) === 1
            ? $matches[1]
            : $function_id;
    }

    /**
     * The value a by-reference parameter is left with when the function-like returns: what the
     * variable passed to it holds after the call.
     *
     * @psalm-mutation-free
     */
    public static function getForMethodArgumentOut(
        string $cased_method_id,
        int $argument_offset,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location = null,
    ): self {
        $specialization_key = $specialization_location
            ? self::getSpecializationKey($specialization_location)
            : null;

        $param = self::getParameter($storage, $argument_offset);

        $method_id = self::getFunctionLikeId($cased_method_id, $storage);

        return self::make(
            $method_id . '#' . ($argument_offset + 1) . (self::$method_suffixes[$method_id] ?? '') . ' out',
            $cased_method_id . '#' . ($argument_offset + 1) . ' out',
            $param?->location,
            $specialization_key,
        );
    }

    /**
     * What the body of a function-like gets calling one of its callable parameters: what the callables passed to
     * that parameter return.
     *
     * @psalm-mutation-free
     */
    public static function getForCallableParamReturn(
        string $cased_method_id,
        int $argument_offset,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location = null,
    ): self {
        $specialization_key = $specialization_location
            ? self::getSpecializationKey($specialization_location)
            : null;

        $param = self::getParameter($storage, $argument_offset);

        return self::make(
            self::getFunctionLikeId($cased_method_id, $storage) . '#' . ($argument_offset + 1) . ' call',
            $cased_method_id . '#' . ($argument_offset + 1) . ' call',
            $param?->location,
            $specialization_key,
        );
    }

    /**
     * What the body of a function-like passes as argument $callable_argument_offset calling one of its callable
     * parameters: what the parameters of the callables passed to that parameter are given.
     *
     * @psalm-mutation-free
     */
    public static function getForCallableParamArgument(
        string $cased_method_id,
        int $argument_offset,
        int $callable_argument_offset,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location = null,
    ): self {
        $specialization_key = $specialization_location
            ? self::getSpecializationKey($specialization_location)
            : null;

        $param = self::getParameter($storage, $argument_offset);

        $suffix = '#' . ($argument_offset + 1) . ' call#' . ($callable_argument_offset + 1);

        return self::make(
            self::getFunctionLikeId($cased_method_id, $storage) . $suffix,
            $cased_method_id . $suffix,
            $param?->location,
            $specialization_key,
        );
    }

    /**
     * The sink of the values of the array a parameter is given, for its value sinks (see
     * FunctionLikeParameter::$value_sinks): the parameter's node flows into it through a fetch of any value.
     *
     * @psalm-mutation-free
     */
    public static function getForArgumentValues(self $param_node, int $taints): self
    {
        return self::deriveFrom($param_node, '[*]', '[*]', $taints);
    }

    /**
     * The sink of the value under the literal key $key of the array a parameter is given, for its key sinks (see
     * FunctionLikeParameter::$key_sinks): the parameter's node flows into it through a fetch of that key.
     *
     * @psalm-mutation-free
     */
    public static function getForArgumentKey(self $param_node, string $key, int $taints): self
    {
        $suffix = "['" . $key . "']";

        return self::deriveFrom($param_node, $suffix, $suffix, $taints);
    }

    /**
     * The node through which the arguments a variadic parameter is given after its first reach the body of the
     * function-like, from $param_node, the node of the parameter. Each of those arguments has the node of its own
     * position (see {@see self::getParameterOffset()}), which the sinks of the parameter are on already: this one
     * has none, so that they don't report what reaches them a second time.
     *
     * @psalm-mutation-free
     */
    public static function getForVariadicArguments(self $param_node): self
    {
        return self::deriveFrom($param_node, self::VARIADIC_ARGUMENTS, '...');
    }

    /**
     * What $node, the node of a parameter or of its variable in the body, holds where it is an object: what the
     * arguments that may be one give it (see TaintFlowGraph::separateObjectArguments())
     *
     * @psalm-mutation-free
     */
    public static function getForObjectArguments(self $node): self
    {
        return self::deriveFrom($node, self::OBJECT_ARGUMENTS, '');
    }

    /**
     * A node of its own for part of what $node holds, at its location and specialized like it: the id of $node is
     * followed by $id_suffix, before its specialization
     *
     * @psalm-mutation-free
     */
    private static function deriveFrom(self $node, string $id_suffix, string $label_suffix, int $taints = 0): self
    {
        return self::make(
            ($node->unspecialized_id ?? $node->id) . $id_suffix,
            $node->label . $label_suffix,
            $node->code_location,
            $node->specialization_key,
            $taints,
        );
    }

    /**
     * Like {@see self::getForMethodArgument()} but resolves the (declaring) method storage from the
     * cased method id itself, via $methods, instead of requiring the caller to hold it. Returns null
     * when the id does not resolve to a stored method (a callable object, or a magic method with no
     * backing storage), so the caller can fall back to {@see self::getForCallableArg()}.
     *
     * Centralises the id -> declaring-storage lookup so every site that mints a `Class::method#offset`
     * node derives the same location and sink taints for the same id -- see the class invariant. When
     * the matched $param is given, the node is keyed by its declared index in the resolved storage
     * (see {@see self::getParameterOffset()}), so a named argument keys the same way here as it does
     * on the storage-carrying path -- otherwise a reordered named argument would attach to the node
     * for whichever parameter happens to sit at the call offset.
     *
     * @psalm-mutation-free
     */
    public static function getForMethodArgumentById(
        Methods $methods,
        string $cased_method_id,
        int $argument_offset,
        ?CodeLocation $specialization_location,
        ?FunctionLikeParameter $param,
    ): ?self {
        $separator_pos = strpos($cased_method_id, '::');

        if ($separator_pos === false) {
            return null;
        }

        $method_id = new MethodIdentifier(
            strtolower(ltrim(substr($cased_method_id, 0, $separator_pos), '\\')),
            strtolower(substr($cased_method_id, $separator_pos + 2)),
        );

        try {
            $declaring_id = $methods->getDeclaringMethodId($method_id);
        } catch (InvalidArgumentException) {
            // not a class, e.g. `object::__invoke` for a callable object
            return null;
        }

        if ($declaring_id === null || !$methods->hasStorage($declaring_id)) {
            return null;
        }

        $storage = $methods->getStorage($declaring_id);

        return self::getForMethodArgument(
            $cased_method_id,
            $param === null ? $argument_offset : self::getParameterOffset($storage, $param, $argument_offset),
            $storage,
            $specialization_location,
        );
    }

    /**
     * The declared parameter index the flows and the body of $storage key the callables given to $param by: unlike
     * its arguments (see getParameterOffset()), every callable a variadic parameter takes is called as the parameter.
     * Falls back to $fallback (the call offset) when $param cannot be located.
     *
     * @psalm-mutation-free
     */
    public static function getCallableParameterOffset(
        FunctionLikeStorage $storage,
        FunctionLikeParameter $param,
        int $fallback,
    ): int {
        foreach ($storage->params as $i => $candidate) {
            if ($candidate->name === $param->name) {
                return $i;
            }
        }

        return $fallback;
    }

    /**
     * The declared parameter index that identifies $param within $storage. Argument nodes are keyed
     * by this rather than by the parameter's position in a given call, so a named argument resolves
     * to the same node as the equivalent positional one -- and as the method body's own parameter
     * node (see {@see FunctionLikeAnalyzer}). For a positional call this is already the call offset,
     * so nothing changes. For a variadic parameter it is the call offset (matching the per-call-position
     * nodes the flow path creates), but never before the variadic's own index: an argument written
     * before it is a named one, which must not take the node of a parameter declared there. Falls back
     * to $fallback (the call offset) when $param cannot be located, keeping id -> parameter
     * deterministic (see the class invariant).
     *
     * @psalm-mutation-free
     */
    public static function getParameterOffset(
        FunctionLikeStorage $storage,
        FunctionLikeParameter $param,
        int $fallback,
    ): int {
        foreach ($storage->params as $i => $candidate) {
            if ($candidate->name === $param->name) {
                return $param->is_variadic ? max($fallback, $i) : $i;
            }
        }

        return $fallback;
    }

    /**
     * The declared index of the parameter of $storage that takes the named argument $name: the one of that name,
     * else the variadic one, else none (the call throws).
     *
     * @psalm-mutation-free
     */
    public static function getParameterOffsetOfNamedArgument(FunctionLikeStorage $storage, string $name): ?int
    {
        $variadic_offset = null;

        foreach ($storage->params as $i => $candidate) {
            if ($candidate->name === $name) {
                return $i;
            }

            if ($candidate->is_variadic) {
                $variadic_offset = $i;
            }
        }

        return $variadic_offset;
    }

    /**
     * The value of $node narrowed to a type that cannot carry taints, e.g. a literal string.
     *
     * Data flows from $node to it, but no taint does, so that the narrowed value takes none: see
     * Reconciler. It stands for $node when types compare their parent nodes (see
     * getNarrowedNodeId()). $node itself if it is one already.
     *
     * @psalm-mutation-free
     */
    public static function getForNarrowingToScalar(self $node): self
    {
        if (str_starts_with($node->id, self::NARROWED_TO_SCALAR)) {
            return $node;
        }

        // $node's location is a function of its id, so of this id too: see the class invariant
        return self::make(
            self::NARROWED_TO_SCALAR . ($node->getNarrowedNodeId() ?? $node->id),
            $node->label,
            $node->code_location,
        );
    }

    /**
     * The node of a value of $node narrowed to a type that can't carry the taints $taints, which $node's type
     * could (e.g. a scalar narrowed from mixed, nosql)
     *
     * Data flows from $node to it, but those taints don't, so that the narrowed value doesn't take them: see
     * Reconciler. Like the nodes of getForNarrowingToScalar(), it stands for $node when types compare their
     * parent nodes (see getNarrowedNodeId()). $node itself if it doesn't take those taints already.
     *
     * @psalm-mutation-free
     */
    public static function getForNarrowingAway(self $node, int $taints): self
    {
        if (str_starts_with($node->id, self::NARROWED_TO_SCALAR)) {
            return $node;
        }

        if (str_starts_with($node->id, self::NARROWED_TO_OBJECT)) {
            $base_id = substr($node->id, strlen(self::NARROWED_TO_OBJECT));

            return self::getForNarrowingToObject(
                self::getForNarrowingAway(self::make($base_id, $node->label, $node->code_location), $taints),
            );
        }

        $narrowed_node_id = $node->getNarrowedNodeId();

        if ($narrowed_node_id !== null) {
            $narrowed_taints = (int) substr($node->id, strlen(self::NARROWED_AWAY));

            if (($taints & ~$narrowed_taints) === 0) {
                return $node;
            }

            $taints |= $narrowed_taints;
        }

        // $node's location is a function of its id, so of this id too: see the class invariant
        return self::make(
            self::NARROWED_AWAY . $taints . ': ' . ($narrowed_node_id ?? $node->id),
            $node->label,
            $node->code_location,
        );
    }

    /**
     * The node of a parameter of node $node narrowed to an object: what it is given that is none doesn't reach it (see
     * TaintFlowGraph::separateObjectArguments()). Like the nodes of getForNarrowingToScalar(), it stands for $node when
     * types compare their parent nodes (see getNarrowedNodeId()).
     *
     * @psalm-mutation-free
     */
    public static function getForNarrowingToObject(self $node): self
    {
        // $node's location is a function of its id, so of this id too: see the class invariant
        return self::make(self::NARROWED_TO_OBJECT . $node->id, $node->label, $node->code_location);
    }

    /**
     * The id of the node this one narrows if it is one of getForNarrowingToScalar(), getForNarrowingAway() or
     * getForNarrowingToObject(), else null.
     *
     * @psalm-mutation-free
     */
    public function getNarrowedNodeId(): ?string
    {
        return self::getNarrowedId($this->id);
    }

    /**
     * @psalm-pure
     */
    private static function getNarrowedId(string $id): ?string
    {
        if (str_starts_with($id, self::NARROWED_TO_OBJECT)) {
            $base_id = substr($id, strlen(self::NARROWED_TO_OBJECT));

            return self::getNarrowedId($base_id) ?? $base_id;
        }

        if (str_starts_with($id, self::NARROWED_TO_SCALAR)) {
            return substr($id, strlen(self::NARROWED_TO_SCALAR));
        }

        if (str_starts_with($id, self::NARROWED_AWAY)) {
            return substr($id, (int) strpos($id, ': ', strlen(self::NARROWED_AWAY)) + 2);
        }

        return null;
    }

    /**
     * The node of an array of $node once a check tells it holds nothing under a key (see Reconciler), the
     * removal being made by $removal (its label and location): data flows from $node to it through an
     * overwrite of that key. It holds part of what $node holds, so it is merged away where $node is merged
     * in (see combineParentNodes()). The same removal (by label, wherever it is made) from a node it made,
     * or from one made from such a node, is that node: the key is already gone (e.g. in the next iteration
     * of a loop, or where a check is made again in a context that holds it).
     *
     * @psalm-mutation-free
     */
    public static function getForKeyRemoval(self $node, self $removal): self
    {
        $prefix = self::KEY_REMOVED . strlen($removal->label) . ':' . $removal->label;
        $prefix_length = strlen($prefix);
        $offset = 0;

        while (($base_offset = self::getKeyRemovalBaseOffset($node->id, $offset)) !== null) {
            if (substr_compare($node->id, $prefix, $offset, $prefix_length) === 0) {
                return $node;
            }

            $offset = $base_offset;
        }

        // $removal's location is a function of its id, so of this id too: see the class invariant
        return self::make(
            $prefix . strlen($removal->id) . ':' . $removal->id . $node->id,
            $removal->label,
            $removal->code_location,
        );
    }

    /**
     * The offset in $id of the id of the node the key is removed from, if $id has the id of a node of
     * getForKeyRemoval() at $offset, else null
     *
     * @psalm-pure
     */
    private static function getKeyRemovalBaseOffset(string $id, int $offset): ?int
    {
        if (substr_compare($id, self::KEY_REMOVED, $offset, strlen(self::KEY_REMOVED)) !== 0) {
            return null;
        }

        $offset += strlen(self::KEY_REMOVED);
        $colon = (int) strpos($id, ':', $offset);
        $offset = $colon + 1 + (int) substr($id, $offset, $colon - $offset);
        $colon = (int) strpos($id, ':', $offset);

        return $colon + 1 + (int) substr($id, $offset, $colon - $offset);
    }

    /**
     * The union of $parent_nodes and $other_parent_nodes, without the nodes narrowing others in it (see
     * getForNarrowingToScalar() and getForNarrowingToObject()), which only stand for the nodes they narrow, and
     * without the nodes removing a key from others in it (see getForKeyRemoval()), which only hold part of what
     * those hold. Also where they do so through other such nodes.
     *
     * @param array<string, self> $parent_nodes
     * @param array<string, self> $other_parent_nodes
     * @return array<string, self>
     * @psalm-pure
     */
    public static function combineParentNodes(array $parent_nodes, array $other_parent_nodes): array
    {
        if (!$parent_nodes || !$other_parent_nodes) {
            return $parent_nodes + $other_parent_nodes;
        }

        $parent_nodes += $other_parent_nodes;

        return count($parent_nodes) === 1 ? $parent_nodes : self::withoutNodesOfOthers($parent_nodes);
    }

    /**
     * $parent_nodes without the nodes combineParentNodes() leaves out. Combining many arrays of nodes one at a time
     * goes through all the nodes held each time; leaving nodes out of all of them at the end gives the same nodes.
     *
     * @param array<string, self> $parent_nodes
     * @return array<string, self>
     * @psalm-pure
     */
    public static function withoutNodesOfOthers(array $parent_nodes): array
    {
        foreach ($parent_nodes as $parent_node_id => $_) {
            $base_id = $parent_node_id;

            while (true) {
                $offset = match (true) {
                    str_starts_with($base_id, self::NARROWED_TO_SCALAR) => strlen(self::NARROWED_TO_SCALAR),
                    str_starts_with($base_id, self::NARROWED_TO_OBJECT) => strlen(self::NARROWED_TO_OBJECT),
                    str_starts_with($base_id, self::KEY_REMOVED) => self::getKeyRemovalBaseOffset($base_id, 0),
                    default => null,
                };

                if ($offset === null) {
                    break;
                }

                $base_id = substr($base_id, $offset);

                if (isset($parent_nodes[$base_id])) {
                    unset($parent_nodes[$parent_node_id]);

                    break;
                }
            }
        }

        return $parent_nodes;
    }

    /**
     * Whether one of the nodes $parent_nodes of a variable is $node, or narrows it: the variable may hold its value
     *
     * @param array<string, self> $parent_nodes
     * @psalm-mutation-free
     */
    public static function mayHoldValueOf(array $parent_nodes, self $node): bool
    {
        return isset($parent_nodes[$node->id]) || array_any(
            $parent_nodes,
            static fn(self $parent_node): bool => $parent_node->getNarrowedNodeId() === $node->id,
        );
    }

    /**
     * @param ?string $label what the traces call the node, when that is not $var_id
     * @psalm-pure
     */
    public static function getForAssignment(
        string $var_id,
        CodeLocation $assignment_location,
        ?string $specialization_key = null,
        ?string $label = null,
    ): self {
        // The assignment location is folded into the id, so id -> location is a pure function (see
        // the class invariant): two assignments at the same location get the same id, and nodes at
        // different locations get different ids. This is the only sanctioned way to attach a
        // location that is not derived from a FunctionLikeStorage.
        $id = $var_id . ' from ' . strtolower($assignment_location->file_name)
            . ':' . $assignment_location->raw_file_start . '-' . $assignment_location->raw_file_end
            . self::getAssignmentSuffix($var_id);

        return self::make($id, $label ?? $var_id, $assignment_location, $specialization_key);
    }

    /**
     * The object a method is run on belongs to its body (see $method_suffixes)
     */
    private static function getAssignmentSuffix(string $var_id): string
    {
        if (str_starts_with($var_id, '$this ')) {
            foreach (['$this in ', '$this out of '] as $prefix) {
                if (str_starts_with($var_id, $prefix)) {
                    return self::$method_suffixes[strtolower(substr($var_id, strlen($prefix)))] ?? '';
                }
            }
        }

        return self::$location_suffix;
    }

    /**
     * The suffix of the ids of the nodes at the locations of the body of a trait analyzed for $class, which uses it:
     * short, as there are many
     *
     * @psalm-pure
     */
    public static function getTraitUserSuffix(string $class): string
    {
        return self::TRAIT_USER . hash('crc32b', $class);
    }

    /**
     * $id without the suffixes of a body analyzed for several classes (see $location_suffix and $method_suffixes): the
     * same for all the classes using a trait or inheriting a method
     *
     * @psalm-pure
     */
    public static function withoutClassOfBody(string $id): string
    {
        if (str_contains($id, self::TRAIT_USER)) {
            $id = (string) preg_replace('/' . self::TRAIT_USER . '[0-9a-f]{8}/', '', $id);
        }

        // after a method, a parameter or a location: a key or the id a plugin gives a source may have a ` for ` too
        return str_contains($id, ' for ')
            ? (string) preg_replace('/(^[^ ]+::[^ ]+|:\d+(?:-\d+)?) for [\\\\\w\x80-\xff]+/', '$1', $id)
            : $id;
    }

    /**
     * What the id $id of a node of getForAssignment(), or of a specialized one, has after its location (see
     * $location_suffix), '' if it has nothing
     *
     * @psalm-pure
     */
    public static function getLocationSuffix(string $id): string
    {
        return preg_match('/:\d+(?:-\d+)?((?: for [^ ]+|' . self::TRAIT_USER . '[0-9a-f]{8})+)/', $id, $matches) === 1
            ? $matches[1]
            : '';
    }

    /**
     * @psalm-mutation-free
     */
    public static function getForMethodReturn(
        string $cased_method_id,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location = null,
        int $taints = 0,
        ?string $specialization_key = null,
    ): self {
        if ($specialization_key === null && $specialization_location) {
            $specialization_key = self::getSpecializationKey($specialization_location);
        }

        $method_id = self::getFunctionLikeId($cased_method_id, $storage);

        return self::make(
            $method_id . (self::$method_suffixes[$method_id] ?? ''),
            $cased_method_id,
            self::getReturnLocation($storage),
            $specialization_key,
            $taints,
        );
    }

    /**
     * What the callables given to the parameter at $param_offset of a function-like are called with from a store
     * (`@psalm-flow Store::$data[*] -> $callback()`): of the call specialized to its location, else shared by its calls
     *
     * @psalm-mutation-free
     */
    public static function getForCallableParamStoreRead(
        string $cased_method_id,
        int $param_offset,
        ?CodeLocation $specialization_location,
        FunctionLikeStorage $storage,
    ): self {
        $label = 'store read for the callables of ' . $cased_method_id . '#' . ($param_offset + 1);
        $method_id = self::getFunctionLikeId($cased_method_id, $storage);

        return self::make(
            'store read for the callables of ' . $method_id . '#' . ($param_offset + 1),
            $label,
            null,
            $specialization_location ? self::getSpecializationKey($specialization_location) : null,
        );
    }

    /**
     * The object a method is called on, as the callables given to its parameters get it
     * (`@psalm-flow ($this) -> $callback()`): that of the call specialized to its location, else shared by its calls
     *
     * @psalm-pure
     */
    public static function getForCallReceiver(string $cased_method_id, ?CodeLocation $specialization_location): self
    {
        $label = '$this of ' . $cased_method_id;

        return self::make(
            strtolower($label),
            $label,
            null,
            $specialization_location ? self::getSpecializationKey($specialization_location) : null,
        );
    }

    /**
     * What the virtual calls of a method on a class get from the methods of the classes extending it that may run
     * instead: shared by all those calls, so it has no location.
     *
     * @psalm-pure
     */
    public static function getForReturnDispatch(string $cased_method_id): self
    {
        $label = 'dispatch of ' . $cased_method_id;

        return self::make(strtolower($label), $label, null);
    }

    /**
     * What is sent to the generators a function-like returns (see Generator::send()): the value of its yield
     * expressions.
     *
     * @psalm-mutation-free
     */
    public static function getForGeneratorSend(string $cased_method_id, FunctionLikeStorage $storage): self
    {
        return self::make(
            self::getFunctionLikeId($cased_method_id, $storage) . ' sent',
            'what is sent to ' . $cased_method_id,
            $storage->location,
        );
    }

    /**
     * @psalm-mutation-free
     */
    private static function getReturnLocation(FunctionLikeStorage $storage): ?CodeLocation
    {
        return $storage->return_type_location
            ?: $storage->signature_return_type_location
            ?: $storage->location;
    }

    /**
     * @psalm-mutation-free
     */
    private static function getParameter(FunctionLikeStorage $storage, int $argument_offset): ?FunctionLikeParameter
    {
        $param = $storage->params[$argument_offset] ?? null;

        if (!$param && $storage->params) {
            $last_param = $storage->params[count($storage->params) - 1];
            $param = $last_param->is_variadic ? $last_param : null;
        }

        return $param;
    }


    private static self $forVariableUse;
    /**
     * @psalm-external-mutation-free
     */
    public static function getForVariableUse(): self
    {
        return self::$forVariableUse ??= new self(self::VARIABLE_USE, null, null, 'variable use');
    }


    private static self $forUnknownOrigin;
    /**
     * @psalm-external-mutation-free
     */
    public static function getForUnknownOrigin(): self
    {
        return self::$forUnknownOrigin ??= new self('unknown-origin', null, null, 'unknown origin');
    }

    private static self $forClosureUse;
    /**
     * @psalm-external-mutation-free
     */
    public static function getForClosureUse(): self
    {
        return self::$forClosureUse ??= new self(self::CLOSURE_USE, null, null, 'closure use');
    }

    /**
     * @psalm-mutation-free
     */
    public function setTaints(int $taints): self
    {
        if ($this->taints === $taints) {
            return $this;
        }
        return new self(
            $this->id,
            $this->unspecialized_id,
            $this->specialization_key,
            $this->label,
            $this->code_location,
            $taints,
            $this->taintSource,
            $this->path_types,
        );
    }

    /**
     * Re-key this node under a different (un)specialization while carrying over its identity-derived
     * location, label and flow state unchanged. Used by the taint resolver when it de-specializes or
     * re-specializes a node it already holds. The location is copied from $this, so it can never
     * diverge from the id -- see the class invariant.
     *
     * @psalm-mutation-free
     */
    public function withSpecialization(
        string $id,
        ?string $unspecialized_id,
        ?string $specialization_key,
    ): self {
        return new self(
            $id,
            $unspecialized_id,
            $specialization_key,
            $this->label,
            $this->code_location,
            $this->taints,
            $this->taintSource,
            $this->path_types,
        );
    }

    /**
     * Produce the successor reached when taint flows out of this node along an edge: the same
     * identity, label and location, with updated flow state (taints, provenance and path types).
     * The location is copied from $this, so it can never diverge from the id -- see the class
     * invariant.
     *
     * @param list<string> $path_types
     * @psalm-mutation-free
     */
    public function withFlow(
        int $taints,
        self $taintSource,
        array $path_types,
    ): self {
        return new self(
            $this->id,
            $this->unspecialized_id,
            $this->specialization_key,
            $this->label,
            $this->code_location,
            $taints,
            $taintSource,
            $path_types,
        );
    }

    /**
     * The node a path of type $path_type from node $from_id (if known, $from) goes through, when the analysis
     * added a path of another type between the same nodes (see TaintFlowGraph::mergePath()). It stands for
     * the node the path comes from: its label and location, a pure function of its id, are those of that
     * node.
     *
     * @psalm-mutation-free
     */
    public static function getForPathVariant(string $from_id, ?self $from, string $path_type): self
    {
        return new self(
            $from_id . ' via ' . $path_type,
            null,
            null,
            $from->label ?? $from_id,
            $from?->code_location,
        );
    }

    /**
     * The source of the taints a function-like returns under the keys $keys, outermost first, which leads into its
     * return node $return_node (see FunctionCallReturnTypeFetcher::taintUsingStorage()). Its label and location, a
     * pure function of its id, are those of the return node.
     *
     * @param non-empty-list<string> $keys
     * @psalm-mutation-free
     */
    public static function getForReturnKey(self $return_node, array $keys, int $taints = 0): self
    {
        $suffix = '';
        foreach ($keys as $key) {
            $suffix .= "['" . $key . "']";
        }

        return new self(
            $return_node->id . $suffix,
            null,
            null,
            $return_node->label . $suffix,
            $return_node->code_location,
            $taints,
        );
    }

    /**
     * A node identified only by its id, with no location and no taint state. Used by the
     * variable-use graph, whose nodes are never taint-reporting sites; a null location trivially
     * satisfies the id -> location invariant.
     *
     * @param list<string> $path_types
     * @psalm-pure
     */
    public static function getForVariableUseDestination(string $id, array $path_types = []): self
    {
        return new self($id, null, null, $id, null, 0, null, $path_types);
    }

    /**
     * Rebuilds a node of the graph from what NodeTable keeps of it, with the location it had, so its location is
     * still the one its id has (see the class invariant).
     *
     * @psalm-pure
     */
    public static function fromRow(
        string $id,
        ?string $unspecialized_id,
        ?string $specialization_key,
        string $label,
        ?CodeLocation $code_location,
        int $taints,
    ): self {
        return new self($id, $unspecialized_id, $specialization_key, $label, $code_location, $taints);
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function __toString(): string
    {
        return $this->id;
    }
}
