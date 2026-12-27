<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\CodeLocation\Raw;
use Psalm\Codebase;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Type\Atomic\Scalar as ScalarType;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;

use function array_key_exists;
use function array_key_first;
use function array_pop;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function ksort;
use function ltrim;
use function mb_strimwidth;
use function preg_match;
use function preg_replace;
use function reset;
use function str_contains;
use function str_ends_with;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;

/**
 * Reads the code at the locations of the nodes of the taint graph, for HardcodedSecretSearch: the expressions there,
 * the constants they fetch, and whether a value is written in the code, all of it.
 *
 * A call is described by where the values it gives to the parameters start, the offsets and the names of those
 * parameters, whether an argument is unpacked, and the specialization keys the call may have.
 *
 * @psalm-type WrittenCall = array{
 *     places: array<string, true>,
 *     given: array<int|string, true>,
 *     is_unpacked: bool,
 *     keys: array<string, true>,
 * }
 * @internal
 */
final class WrittenCode
{
    /** How many files are kept parsed: the searches of the sinks go back to the same files */
    private const KEPT_FILES = 500;

    /** @var array<string, list<Stmt>> those of the files read last, the last one read at the end */
    private array $statements = [];

    /**
     * Path of a file of $statements => offsets, packed => the nodes around them (see getNodesAround()): each search
     * goes back through many of the nodes of the others
     *
     * @var array<string, array<int, list<Node>>>
     */
    private array $nodes_around = [];

    /**
     * Path of a file of $statements => start of a function-like => what it returns (see getReturned())
     *
     * @var array<string, array<int, list<Expr>>>
     */
    private array $returned = [];

    /** @var array<lowercase-string, string>|null the paths of the files, by the names specialization keys have */
    private ?array $file_paths = null;

    /** @var array<string, FunctionLikeStorage>|null the functions and the methods declared in the code, by their id */
    private ?array $functions = null;

    /** @var array<string, list<FunctionStorage>> the functions declared in the code, by their lowercase name */
    private array $functions_by_name = [];

    /** @var array<lowercase-string, FileStorage> the scanned file storages, by lowercase path */
    private array $file_storages = [];

    /** @var array<string, ?WrittenExpr> the values of the global constants */
    private array $constants = [];

    /** @var array<string, true> the constants being read, which an invalid constant can be part of itself */
    private array $read_constants = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
    ) {
    }

    /**
     * The nodes of the code containing the code from $start to $end, the innermost last
     *
     * @return list<Node>
     */
    public function getNodesAround(string $file_path, int $start, int $end): array
    {
        $nodes = $this->getStatements($file_path);
        $key = ($start << 32) | $end;

        if (isset($this->nodes_around[$file_path][$key])) {
            return $this->nodes_around[$file_path][$key];
        }

        $around = [];

        while (($node = self::getChildAround($nodes, $start, $end)) !== null) {
            $around[] = $node;
            $nodes = self::getChildren($node);
        }

        return $this->nodes_around[$file_path][$key] = $around;
    }

    /** @return list<Node> */
    private static function getChildren(Node $node): array
    {
        $children = [];

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $value */
            $value = $node->{$name};

            /** @var mixed $child */
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Node) {
                    $children[] = $child;
                }
            }
        }

        return $children;
    }

    /**
     * What the innermost function-like of $around, in the file $file_path, returns, nothing for a generator: what it
     * returns isn't what its calls give back
     *
     * @param list<Node> $around
     * @return list<Expr>
     */
    public function getReturned(string $file_path, array $around): array
    {
        foreach (array_reverse($around) as $function) {
            if ($function instanceof Expr\ArrowFunction) {
                return [$function->expr];
            }

            if ($function instanceof FunctionLike) {
                return $this->returned[$file_path][$function->getStartFilePos()]
                    ??= self::getReturnedBy($function->getStmts() ?? []);
            }
        }

        return [];
    }

    /**
     * @param array<Node> $nodes
     * @return list<Expr>
     */
    private static function getReturnedBy(array $nodes): array
    {
        $returned = [];

        while (($node = array_pop($nodes)) !== null) {
            if ($node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom) {
                return [];
            }

            if ($node instanceof Stmt\Return_ && $node->expr !== null) {
                $returned[$node->getStartFilePos()] = $node->expr;
            }

            if (!$node instanceof FunctionLike && !$node instanceof Stmt\ClassLike) {
                foreach (self::getChildren($node) as $child) {
                    $nodes[] = $child;
                }
            }
        }

        ksort($returned);

        return array_values($returned);
    }

    /** @return list<Stmt> */
    private function getStatements(string $file_path): array
    {
        $statements = $this->statements[$file_path] ?? null;
        if ($statements === null) {
            $statements = $this->codebase->getStatementsForFile($file_path);
            // the parser keeps those of all files, for the next runs of the server and of the diff
            if (!$this->codebase->diff_methods && !$this->codebase->language_server && !$this->codebase->server_mode) {
                $this->codebase->statements_provider->evictStatements($file_path);
                $this->codebase->file_provider->forgetContents($file_path);
            }
        }
        unset($this->statements[$file_path]);
        $this->statements[$file_path] = $statements;

        if (count($this->statements) > self::KEPT_FILES) {
            $evicted = array_key_first($this->statements);
            unset($this->statements[$evicted], $this->nodes_around[$evicted], $this->returned[$evicted]);
        }

        return $statements;
    }

    /**
     * The type of a function-like, which its return node is at, may be in its docblock
     *
     * @param list<Node> $nodes
     * @psalm-pure
     */
    private static function getChildAround(array $nodes, int $start, int $end): ?Node
    {
        foreach ($nodes as $node) {
            if (($node->getDocComment()?->getStartFilePos() ?? $node->getStartFilePos()) <= $start
                && $node->getEndFilePos() >= $end
            ) {
                return $node;
            }
        }

        return null;
    }

    /**
     * The path of the file of name $file_name in the ids of nodes
     */
    private function getFilePath(string $file_name): ?string
    {
        if ($this->file_paths === null) {
            $this->file_paths = [];
            foreach (FileStorageProvider::getAll() as $storage) {
                $this->file_paths[strtolower($this->codebase->config->shortenFileName($storage->file_path))]
                    = $storage->file_path;
            }
        }

        return $this->file_paths[$file_name] ?? null;
    }

    /**
     * The label, the file and the offsets of the node $id (see DataFlowNode::getForAssignment()), null if it has none
     *
     * @return array{string, string, int, int}|null
     */
    public function getPlace(string $id): ?array
    {
        if (preg_match('/^(.+) from (.+):(\d+)-(\d+)/sD', $id, $matches) !== 1) {
            return null;
        }

        $file_path = $this->getFilePath($matches[2]);

        return $file_path === null ? null : [$matches[1], $file_path, (int) $matches[3], (int) $matches[4]];
    }

    /**
     * The call of the builtin function $function_id at $specialization_key (see DataFlowNode::getSpecializationKey())
     */
    public function getCall(string $function_id, string $specialization_key): ?WrittenExpr
    {
        $place = $this->getSpecializedPlace($specialization_key);
        if ($place === null) {
            return null;
        }

        [$file_path, $start] = $place;
        $around = $this->getNodesAround($file_path, $start, $start);

        foreach ($around as $node) {
            if ($node instanceof Expr\FuncCall
                && $node->getStartFilePos() === $start
                && $this->getBuiltinFunction($node, $file_path) === $function_id
            ) {
                return new WrittenExpr($node, $file_path, self::getClass($around));
            }
        }

        return null;
    }

    /** @return WrittenCall|null the call at $specialization_key (see DataFlowNode::getSpecializationKey()) */
    public function getSpecializedCall(string $specialization_key): ?array
    {
        $place = $this->getSpecializedPlace($specialization_key);
        if ($place === null) {
            return null;
        }

        [$file_path, $start] = $place;
        foreach (array_reverse($this->getNodesAround($file_path, $start, $start)) as $node) {
            if ($node instanceof Expr\CallLike && in_array($start, self::getKeyOffsets($node), true)) {
                return $node->isFirstClassCallable() ? null : $this->describeCall($node, $file_path);
            }
        }

        return null;
    }

    /**
     * The calls of $function_id that may give the node at these offsets of $file_path what it returns or, if $offset
     * isn't null, what it leaves in its argument there. If $function_id is null, the call is the one at the offsets. If
     * $is_returned, the node is that of what the function-like there returns. None if they aren't known.
     *
     * @return list<WrittenCall>
     */
    public function getCallsGiving(
        string $file_path,
        int $start,
        int $end,
        ?string $function_id,
        ?int $offset,
        bool $is_returned,
    ): array {
        $around = $this->getNodesAround($file_path, $start, $end);

        if ($function_id === null) {
            foreach (array_reverse($around) as $node) {
                if ($node instanceof Expr\CallLike) {
                    return $node->isFirstClassCallable() ? [] : [$this->describeCall($node, $file_path)];
                }
            }

            return [];
        }

        $name = (string) preg_replace('/^.*(?:::|\\\\)|@[0-9a-f]+$/', '', $function_id);
        $is_method = str_contains($function_id, '::');

        if ($offset === null && !$is_returned) {
            $value = self::getValueAround($around);

            return $value === null ? [] : $this->findCalls([$value], $name, $is_method, $file_path);
        }

        $body = $this->getStatements($file_path);
        foreach ($around as $node) {
            if ($node instanceof FunctionLike) {
                $body = [$node];
            }
        }

        // the variables read there, which one of the calls is given
        $variables = [];
        if (!$is_returned) {
            foreach ((new NodeFinder())->findInstanceOf(array_slice($around, -1), Expr\Variable::class) as $variable) {
                if (is_string($variable->name)) {
                    $variables[$variable->name] = true;
                }
            }
        }

        return $this->findCalls($body, $name, $is_method, $file_path, (int) $offset, $variables);
    }

    /**
     * The expression the innermost of $around gets its value from: itself, or what is assigned to it
     *
     * @param list<Node> $around
     * @psalm-capabilities read-props
     */
    private static function getValueAround(array $around): ?Expr
    {
        while ($around !== [] && !$around[count($around) - 1] instanceof Expr) {
            array_pop($around);
        }

        $value = null;
        while (($node = array_pop($around)) !== null) {
            $parent = $around[count($around) - 1] ?? null;
            if ($node instanceof Expr) {
                $value = $node;
            }

            if (($parent instanceof Expr\Assign
                    || $parent instanceof Expr\AssignRef
                    || $parent instanceof Expr\AssignOp
                    || $parent instanceof Stmt\Foreach_)
                && $node !== $parent->expr
            ) {
                return $parent instanceof Expr ? $parent : $parent->expr;
            }

            if (!$parent instanceof Node\ArrayItem
                && !$parent instanceof Expr\List_
                && !$parent instanceof Expr\Array_
            ) {
                return $value;
            }
        }

        return $value;
    }

    /**
     * The calls in $nodes of a function or a method named $name, those giving it one of $variables at $offset if there
     * are any. None if it may also be called in another way.
     *
     * @param array<Node> $nodes
     * @param array<string, true> $variables
     * @return list<WrittenCall>
     */
    private function findCalls(
        array $nodes,
        string $name,
        bool $is_method,
        string $file_path,
        int $offset = 0,
        array $variables = [],
    ): array {
        $calls = [];
        $calls_of_variables = [];

        foreach ((new NodeFinder())->findInstanceOf($nodes, Expr\CallLike::class) as $call) {
            if (!self::isNamedCall($call) || $call instanceof Expr\FuncCall === $is_method) {
                continue;
            }

            $called = $call->name;
            if ($called instanceof Expr) {
                return [];
            }
            if (strtolower($called instanceof Node\Name ? $called->getLast() : $called->name) !== $name) {
                continue;
            }
            if ($call->isFirstClassCallable()) {
                return [];
            }

            $calls[] = $this->describeCall($call, $file_path);

            $argument = $call->getRawArgs()[$offset] ?? null;
            $variable = $argument instanceof Arg ? $argument->value : null;
            while ($variable instanceof Expr\ArrayDimFetch
                || $variable instanceof Expr\PropertyFetch
                || $variable instanceof Expr\NullsafePropertyFetch
            ) {
                $variable = $variable->var;
            }
            if ($variable instanceof Expr\Variable
                && is_string($variable->name)
                && isset($variables[$variable->name])
            ) {
                $calls_of_variables[] = $calls[count($calls) - 1];
            }
        }

        return $calls_of_variables === [] ? $calls : $calls_of_variables;
    }

    /** @return WrittenCall */
    private function describeCall(Expr\CallLike $call, string $file_path): array
    {
        $places = [];
        $given = [];
        $is_unpacked = false;

        foreach ($call->getRawArgs() as $i => $arg) {
            if ($arg instanceof Arg) {
                $places[$file_path . ':' . $arg->value->getStartFilePos()] = true;
                $given[$arg->name === null ? $i : $arg->name->name] = true;
                $is_unpacked = $is_unpacked || $arg->unpack;
            }
        }

        if ($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall) {
            $places[$file_path . ':' . $call->var->getStartFilePos()] = true;
        }

        $keys = [];
        $file_name = strtolower($this->codebase->config->shortenFileName($file_path));
        foreach (self::getKeyOffsets($call) as $offset) {
            $keys[$file_name . ':' . $offset] = true;
        }

        return ['places' => $places, 'given' => $given, 'is_unpacked' => $is_unpacked, 'keys' => $keys];
    }

    /**
     * The offsets the specialization keys of a call may have
     *
     * @return list<int>
     * @psalm-capabilities read-props
     */
    private static function getKeyOffsets(Expr\CallLike $call): array
    {
        return self::isNamedCall($call)
            ? [$call->getStartFilePos(), $call->name->getStartFilePos()]
            : [$call->getStartFilePos()];
    }

    /**
     * Whether $call calls a function or a method by a name
     *
     * @psalm-assert-if-true Expr\FuncCall|Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call
     * @psalm-pure
     */
    private static function isNamedCall(Expr\CallLike $call): bool
    {
        return $call instanceof Expr\FuncCall
            || $call instanceof Expr\MethodCall
            || $call instanceof Expr\NullsafeMethodCall
            || $call instanceof Expr\StaticCall;
    }

    /** @return array{string, int}|null the file and the offset of a specialization key */
    private function getSpecializedPlace(string $specialization_key): ?array
    {
        $pos = (int) strrpos($specialization_key, ':');
        // a body analyzed for an inheriting class has a suffix
        while ($pos > 0 && $this->getFilePath(substr($specialization_key, 0, $pos)) === null) {
            $pos = (int) strrpos(substr($specialization_key, 0, $pos), ':');
        }

        $file_path = $this->getFilePath(substr($specialization_key, 0, $pos));

        return $file_path === null ? null : [$file_path, (int) substr($specialization_key, $pos + 1)];
    }

    /**
     * The name of the class the innermost of $around is in
     *
     * @param list<Node> $around
     * @psalm-capabilities read-props
     */
    public static function getClass(array $around): ?string
    {
        foreach (array_reverse($around) as $node) {
            if ($node instanceof Stmt\ClassLike) {
                if ($node->name === null) {
                    return null;
                }

                foreach ($around as $namespace) {
                    if ($namespace instanceof Stmt\Namespace_ && $namespace->name !== null) {
                        return $namespace->name->toString() . '\\' . $node->name->toString();
                    }
                }

                return $node->name->toString();
            }
        }

        return null;
    }

    /**
     * The lowercase name of the builtin function $call calls, null if it calls anything else
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function getBuiltinFunction(Expr\FuncCall $call, string $file_path): ?string
    {
        if (!$call->name instanceof Node\Name || $call->isFirstClassCallable()) {
            return null;
        }

        $function_id = strtolower($call->name->getAttribute('resolvedName') ?? $call->name->toString());

        return InternalCallMapHandler::inCallMap($function_id) && $this->getDeclaredFunction($call, $file_path) === null
            ? $function_id
            : null;
    }

    /**
     * The id of the function declared in the code $call calls, null if it calls anything else
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function getDeclaredFunction(Expr\FuncCall $call, string $file_path): ?string
    {
        if (!$call->name instanceof Node\Name || $call->isFirstClassCallable()) {
            return null;
        }

        $resolved_name = $call->name->getAttribute('resolvedName');
        $namespaced_name = $call->name->getAttribute('namespacedName');

        if ($this->functions === null) {
            $this->getFunction('');
        }

        $stubbed_functions = $this->codebase->functions->getAllStubbedFunctions();
        $file_storage = $this->file_storages[strtolower($file_path)] ?? null;

        foreach ([$resolved_name, $namespaced_name, $call->name->toString()] as $name) {
            $function_id = is_string($name) ? strtolower($name) : '';

            if ($function_id === '') {
                continue;
            }

            if (isset($stubbed_functions[$function_id])) {
                $storage = $stubbed_functions[$function_id];

                if (!$storage->builtin && $storage->location !== null) {
                    return DataFlowNode::getFunctionLikeId($function_id, $storage);
                }

                continue;
            }

            if ($file_storage !== null && isset($file_storage->functions[$function_id])) {
                $storage = $file_storage->functions[$function_id];

                if (!$storage->builtin && $storage->location !== null) {
                    return DataFlowNode::getFunctionLikeId($function_id, $storage);
                }

                continue;
            }

            if (InternalCallMapHandler::inCallMap($function_id)) {
                continue;
            }

            if ($file_storage !== null && isset($file_storage->declaring_function_ids[$function_id])) {
                $declaring_path = strtolower($file_storage->declaring_function_ids[$function_id]);
                $storage = $this->file_storages[$declaring_path]->functions[$function_id] ?? null;

                if ($storage !== null && !$storage->builtin && $storage->location !== null) {
                    return DataFlowNode::getFunctionLikeId($function_id, $storage);
                }
            }

            if (isset($this->functions_by_name[$function_id]) && count($this->functions_by_name[$function_id]) === 1) {
                return DataFlowNode::getFunctionLikeId($function_id, $this->functions_by_name[$function_id][0]);
            }
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function getFunction(string $function_id): ?FunctionLikeStorage
    {
        if ($this->functions === null) {
            $this->functions = [];
            $this->functions_by_name = [];
            $this->file_storages = [];
            foreach (FileStorageProvider::getAll() as $storage) {
                $this->file_storages[strtolower($storage->file_path)] = $storage;

                foreach ($storage->functions as $id => $function_storage) {
                    if (!$function_storage->builtin && $function_storage->location !== null) {
                        $this->functions[DataFlowNode::getFunctionLikeId($id, $function_storage)] = $function_storage;
                        $this->functions_by_name[$id][] = $function_storage;
                    }
                }

                foreach ($storage->classlikes_in_file as $class) {
                    foreach ($this->codebase->classlike_storage_provider->has($class)
                        ? $this->codebase->classlike_storage_provider->get($class)->methods
                        : [] as $name => $method_storage) {
                        if ($method_storage->location !== null) {
                            $this->functions[strtolower($class) . '::' . $name] = $method_storage;
                        }
                    }
                }
            }
        }

        return $this->functions[$function_id] ?? null;
    }

    /**
     * The id of the method a class inherits, or has from a trait, as $id: $id itself if it declares it, or if $id is
     * the id of anything else
     *
     * @psalm-capabilities read-props
     */
    public function getDeclaringId(string $id): string
    {
        $pos = strpos($id, '::');
        $class = $pos === false ? '' : substr($id, 0, $pos);
        if ($pos === false || !$this->codebase->classlike_storage_provider->has($class)) {
            return $id;
        }

        $storage = $this->codebase->classlike_storage_provider->get($class);
        $method_id = $storage->declaring_method_ids[substr($id, $pos + 2)] ?? null;

        return $method_id === null ? $id : strtolower((string) $method_id);
    }

    /**
     * Whether the parameter, the returned value or the property of id $id, of the function $function_id if it isn't a
     * property, may have items or properties, and whether it may be a string, going by its type
     *
     * @return array{bool, bool}
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function getPossibleValues(string $id, string $function_id): array
    {
        $type = null;

        if (str_ends_with($function_id, '::__tostring')) {
            return [str_contains($id, '#'), true];
        }

        if (preg_match('/^([^ #]+)::\$([^ ]+)$/D', $id, $matches) === 1) {
            $type = $this->getPropertyType($matches[1], $matches[2]);
        } elseif (!str_contains($id, ' from ') && !str_ends_with($id, ' out') && !str_ends_with($id, ' sent')) {
            $storage = $this->getFunction((string) preg_replace('/^dispatch of /', '', $function_id));
            if (preg_match('/#(\d+)(?= |$)/', $id, $matches) === 1) {
                $param = $storage?->params[(int) $matches[1] - 1] ?? null;
                $type = $param === null || $param->is_variadic || str_contains($id, ' call#')
                    ? null
                    : $param->type ?? $param->signature_type;
            } elseif ($storage !== null) {
                $type = $storage->return_type ?? $storage->signature_return_type;
            }
        }

        if ($type === null) {
            return [true, true];
        }

        $can_have_items = $can_be_string = false;
        foreach ($type->getAtomicTypes() as $atomic_type) {
            $can_have_items = $can_have_items
                || !($atomic_type instanceof ScalarType
                    || $atomic_type instanceof TNull
                    || $atomic_type instanceof TVoid
                    || $atomic_type instanceof TNever);
            $can_be_string = $can_be_string
                || !($atomic_type instanceof TInt
                    || $atomic_type instanceof TFloat
                    || $atomic_type instanceof TBool
                    || $atomic_type instanceof TNull
                    || $atomic_type instanceof TVoid
                    || $atomic_type instanceof TNever);
        }

        return [$can_have_items, $can_be_string];
    }

    /**
     * @psalm-capabilities read-props
     */
    private function getPropertyType(string $class, string $name): ?Union
    {
        if (!$this->codebase->classlike_storage_provider->has($class)) {
            return null;
        }

        $storage = $this->codebase->classlike_storage_provider->get($class);
        $declaring_class = $storage->declaring_property_ids[$name] ?? $class;
        $property = $this->codebase->classlike_storage_provider->get($declaring_class)->properties[$name] ?? null;

        return $property->type ?? $property?->signature_type;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function isBuiltinFunction(string $function_id): bool
    {
        return InternalCallMapHandler::inCallMap($function_id) && $this->getFunction($function_id) === null;
    }

    /**
     * Whether what the builtin function returns is computed from its arguments, and nothing else
     */
    public function isComputed(string $function_id): bool
    {
        return $this->codebase->functions->getCallMapFunctionCapabilities(
            null,
            $this->codebase,
            $function_id,
            null,
        ) === Capabilities::NONE;
    }

    /**
     * Whether the value of $value is written in the code, all of it: literals and constants, and what is computed from
     * them
     */
    public function isWritten(WrittenExpr $value): bool
    {
        $expr = $value->expr;

        if ($expr instanceof Scalar\InterpolatedString || $expr instanceof Expr\BinaryOp\Concat) {
            foreach (self::getJoinedParts($value) as $part) {
                if (!$this->isWritten($part)) {
                    return false;
                }
            }

            return true;
        }

        if ($expr instanceof Scalar) {
            return !$expr instanceof Scalar\MagicConst;
        }

        if ($expr instanceof Expr\Array_) {
            foreach ($expr->items as $item) {
                if (!$this->isWritten($value->with($item->value))
                    || ($item->key !== null && !$this->isWritten($value->with($item->key)))
                ) {
                    return false;
                }
            }

            return true;
        }

        if ($expr instanceof Expr\BinaryOp) {
            return $this->isWritten($value->with($expr->left)) && $this->isWritten($value->with($expr->right));
        }

        if ($expr instanceof Expr\Cast
            || $expr instanceof Expr\ErrorSuppress
            || $expr instanceof Expr\UnaryMinus
            || $expr instanceof Expr\UnaryPlus
        ) {
            return $this->isWritten($value->with($expr->expr));
        }

        if ($expr instanceof Expr\ArrayDimFetch) {
            return $expr->dim !== null
                && $this->isWritten($value->with($expr->var))
                && $this->isWritten($value->with($expr->dim));
        }

        if ($expr instanceof Expr\FuncCall) {
            $function_id = $this->getBuiltinFunction($expr, $value->file_path);

            if ($function_id === null || $expr->args === [] || !$this->isComputed($function_id)) {
                return false;
            }

            foreach ($expr->getArgs() as $arg) {
                if ($arg->unpack || !$this->isWritten($value->with($arg->value))) {
                    return false;
                }
            }

            return true;
        }

        $constant = $this->getConstant($value);

        if ($constant !== null) {
            return $this->read($constant, $this->isWritten(...)) === true;
        }

        return $expr instanceof Expr\ConstFetch
            && (in_array($expr->name->toLowerString(), ['true', 'false', 'null'], true)
                || $this->codebase->getStubbedConstantType($expr->name->toString()) !== null);
    }

    /**
     * What $read returns for $constant, the value of a constant, null for one whose value has itself in it, which PHP
     * refuses
     *
     * @template T
     * @param callable[_](WrittenExpr): T $read
     * @return T|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function read(WrittenExpr $constant, callable $read): mixed
    {
        $id = $constant->file_path . ':' . $constant->expr->getStartFilePos();

        if (isset($this->read_constants[$id])) {
            return null;
        }

        $this->read_constants[$id] = true;
        $result = $read($constant);
        unset($this->read_constants[$id]);

        return $result;
    }

    /**
     * The parts of a string an interpolation or a concatenation joins
     *
     * @return list<WrittenExpr>
     */
    public static function getJoinedParts(WrittenExpr $value): array
    {
        $expr = $value->expr;

        if ($expr instanceof Expr\BinaryOp\Concat) {
            return [
                ...self::getJoinedParts($value->with($expr->left)),
                ...self::getJoinedParts($value->with($expr->right)),
            ];
        }

        if (!$expr instanceof Scalar\InterpolatedString) {
            return [$value];
        }

        $parts = [];
        foreach ($expr->parts as $part) {
            $parts[] = $value->with(
                $part instanceof Expr ? $part : new Scalar\String_($part->value, $part->getAttributes()),
            );
        }

        return $parts;
    }

    /**
     * The id of the method giving the string the object $new creates is converted to, null if its class has none
     *
     * @psalm-capabilities read-props
     */
    public function getStringConversion(WrittenExpr $value, Expr\New_ $new): ?string
    {
        $class = $new->class instanceof Node\Name ? $this->getFetchedClass($new->class, $value->class) : null;

        if ($class === null || !$this->codebase->classlike_storage_provider->has($class)) {
            return null;
        }

        $method_ids = $this->codebase->classlike_storage_provider->get($class)->declaring_method_ids;

        return isset($method_ids['__tostring']) ? strtolower((string) $method_ids['__tostring']) : null;
    }

    /**
     * The value of the constant of a class, the case of an enum or the global constant $fetch fetches, null if it isn't
     * one, or not one declared in the code
     */
    public function getConstant(WrittenExpr $fetch): ?WrittenExpr
    {
        $expr = $fetch->expr;

        if ($expr instanceof Expr\ConstFetch) {
            return $this->getGlobalConstant($expr->name);
        }

        // the value of a case of an enum
        if ($expr instanceof Expr\PropertyFetch
            && $expr->name instanceof Node\Identifier
            && $expr->name->toString() === 'value'
        ) {
            $expr = $expr->var;
        }

        if (!$expr instanceof Expr\ClassConstFetch
            || !$expr->class instanceof Node\Name
            || !$expr->name instanceof Node\Identifier
        ) {
            return null;
        }

        $class = $this->getFetchedClass($expr->class, $fetch->class);
        $name = $expr->name->toString();
        if ($class === null || !$this->codebase->classlike_storage_provider->has($class)) {
            return null;
        }

        $storage = $this->codebase->classlike_storage_provider->get($class);
        $location = $expr === $fetch->expr
            ? $storage->constants[$name]->stmt_location ?? null
            : $storage->enum_cases[$name]->stmt_location ?? null;

        if ($location === null) {
            return null;
        }

        $around = $this->getNodesAround($location->file_path, $location->raw_file_start, $location->raw_file_end);
        $statement = $around[count($around) - 1] ?? null;
        $declaring_class = self::getClass($around);

        if ($statement instanceof Stmt\EnumCase && $statement->expr !== null) {
            return new WrittenExpr($statement->expr, $location->file_path, $declaring_class);
        }

        foreach ($around as $node) {
            foreach ($node instanceof Stmt\ClassConst ? $node->consts : [] as $const) {
                if ($const->name->toString() === $name) {
                    return new WrittenExpr($const->value, $location->file_path, $declaring_class);
                }
            }
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props
     */
    private function getFetchedClass(Node\Name $name, ?string $class): ?string
    {
        $special_name = strtolower($name->toString());

        if (in_array($special_name, ['self', 'static'], true)) {
            return $class;
        }

        if ($special_name === 'parent') {
            return $class !== null && $this->codebase->classlike_storage_provider->has($class)
                ? $this->codebase->classlike_storage_provider->get($class)->parent_class
                : null;
        }

        return $name->getAttribute('resolvedName') ?? $name->toString();
    }

    private function getGlobalConstant(Node\Name $name): ?WrittenExpr
    {
        $resolved_name = $name->getAttribute('resolvedName');
        $namespaced_name = $name->getAttribute('namespacedName');

        foreach ([$resolved_name, $namespaced_name, $name->toString()] as $constant_name) {
            if (!is_string($constant_name)) {
                continue;
            }

            if (!array_key_exists($constant_name, $this->constants)) {
                $this->constants[$constant_name] = $this->findGlobalConstant($constant_name);
            }

            if ($this->constants[$constant_name] !== null) {
                return $this->constants[$constant_name];
            }
        }

        return null;
    }

    private function findGlobalConstant(string $name): ?WrittenExpr
    {
        $file_paths = [];
        foreach (FileStorageProvider::getAll() as $storage) {
            if (isset($storage->declaring_constants[$name])) {
                $file_paths[$storage->declaring_constants[$name]] = true;
            }
        }

        // one declared in several files may have any of their values
        if (count($file_paths) !== 1) {
            return null;
        }

        $file_path = array_key_first($file_paths);
        $values = [];
        $statements = $this->getStatements($file_path);
        $namespaces = [['', $statements]];
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Namespace_) {
                $namespace = $statement->name === null ? '' : $statement->name->toString() . '\\';
                $namespaces[] = [$namespace, $statement->stmts];
            }
        }

        foreach ($namespaces as [$namespace, $namespace_statements]) {
            foreach ((new NodeFinder())->findInstanceOf($namespace_statements, Stmt\Const_::class) as $statement) {
                foreach ($statement->consts as $const) {
                    if ($namespace . $const->name->toString() === $name) {
                        $values[$const->value->getStartFilePos()] = $const->value;
                    }
                }
            }
        }

        foreach ((new NodeFinder())->findInstanceOf($statements, Expr\FuncCall::class) as $call) {
            $args = $call->isFirstClassCallable() ? [] : $call->getArgs();

            if ($this->getBuiltinFunction($call, $file_path) === 'define'
                && isset($args[1])
                && $args[0]->value instanceof Scalar\String_
                && ltrim($args[0]->value->value, '\\') === $name
            ) {
                $values[$args[1]->value->getStartFilePos()] = $args[1]->value;
            }
        }

        return count($values) === 1 ? new WrittenExpr(reset($values), $file_path, null) : null;
    }

    /**
     * The value the static variable $name of the function or method $function_id starts with
     */
    public function getStaticVariable(string $function_id, string $name): ?WrittenExpr
    {
        $location = $this->getFunction($function_id)?->location;
        if ($location === null) {
            return null;
        }

        $around = $this->getNodesAround($location->file_path, $location->raw_file_start, $location->raw_file_end);

        foreach (array_reverse($around) as $node) {
            if ($node instanceof FunctionLike) {
                $static_variables = (new NodeFinder())->findInstanceOf($node->getStmts() ?? [], Node\StaticVar::class);
                foreach ($static_variables as $static) {
                    if ($static->var->name === $name && $static->default !== null) {
                        return new WrittenExpr($static->default, $location->file_path, self::getClass($around));
                    }
                }

                return null;
            }
        }

        return null;
    }

    /**
     * The default value of the property $property_id (`Class::$name`)
     */
    public function getPropertyDefault(string $property_id): ?WrittenExpr
    {
        [$class, $name] = explode('::$', $property_id, 2) + ['', ''];

        if (!$this->codebase->classlike_storage_provider->has($class)) {
            return null;
        }

        $declaring_class = $this->codebase->classlike_storage_provider->get($class)->declaring_property_ids[$name]
            ?? $class;
        $location = $this->codebase->classlike_storage_provider->get($declaring_class)->properties[$name]->location
            ?? null;

        if ($location === null) {
            return null;
        }

        $around = $this->getNodesAround($location->file_path, $location->raw_file_start, $location->raw_file_end);

        foreach (array_reverse($around) as $node) {
            if ($node instanceof Stmt\Property) {
                foreach ($node->props as $property) {
                    if ($property->name->toString() === $name && $property->default !== null) {
                        return new WrittenExpr($property->default, $location->file_path, self::getClass($around));
                    }
                }
            }
        }

        return null;
    }

    /**
     * The key of the array item or fetch $key, quoted as the paths of the graph have it, null if it isn't known
     */
    public function getKey(WrittenExpr $key): ?string
    {
        $expr = $key->expr;

        if ($expr instanceof Scalar\String_) {
            return "'" . $expr->value . "'";
        }

        if ($expr instanceof Scalar\Int_) {
            return "'" . $expr->value . "'";
        }

        $constant = $this->getConstant($key);

        return $constant === null ? null : $this->read($constant, $this->getKey(...));
    }

    /**
     * The start of the code of $value
     */
    public function getSnippet(WrittenExpr $value): string
    {
        $start = $value->expr->getStartFilePos();
        $code = substr(
            $this->codebase->getFileContents($value->file_path),
            $start,
            $value->expr->getEndFilePos() + 1 - $start,
        );

        return mb_strimwidth((string) preg_replace('/\s+/', ' ', $code), 0, 32, '...');
    }

    public function getLocation(WrittenExpr $value): CodeLocation
    {
        return new Raw(
            $this->codebase->getFileContents($value->file_path),
            $value->file_path,
            $this->codebase->config->shortenFileName($value->file_path),
            $value->expr->getStartFilePos(),
            $value->expr->getEndFilePos(),
        );
    }
}
