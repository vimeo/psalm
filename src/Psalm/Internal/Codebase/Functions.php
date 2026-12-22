<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Exception;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Closure as ClosureNode;
use PhpParser\Node\Expr\ConstFetch;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\DynamicFunctionStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\FunctionExistenceProvider;
use Psalm\Internal\Provider\FunctionParamsProvider;
use Psalm\Internal\Provider\FunctionReturnTypeProvider;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\StatementsSource;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Type\Atomic\TNamedObject;
use UnexpectedValueException;

use function array_shift;
use function count;
use function end;
use function explode;
use function implode;
use function in_array;
use function is_bool;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcmp;
use function strtolower;
use function substr;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class Functions
{
    /**
     * @var array<lowercase-string, FunctionStorage>
     */
    private static array $stubbed_functions;

    public FunctionReturnTypeProvider $return_type_provider;

    public FunctionExistenceProvider $existence_provider;

    public FunctionParamsProvider $params_provider;

    public DynamicFunctionStorageProvider $dynamic_storage_provider;

    public function __construct(
        private readonly FileStorageProvider $file_storage_provider,
        private readonly Reflection $reflection,
    ) {
        $this->return_type_provider = new FunctionReturnTypeProvider();
        $this->existence_provider = new FunctionExistenceProvider();
        $this->params_provider = new FunctionParamsProvider();
        $this->dynamic_storage_provider = new DynamicFunctionStorageProvider();

        self::$stubbed_functions = [];
    }

    /**
     * @param non-empty-lowercase-string $function_id
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function getStorage(
        ?StatementsAnalyzer $statements_analyzer,
        string $function_id,
        ?string $root_file_path = null,
        ?string $checked_file_path = null,
    ): FunctionStorage {
        $storage = $this->findStorage($statements_analyzer, $function_id, $root_file_path, $checked_file_path);

        if ($storage === null) {
            throw new UnexpectedValueException(
                'Expecting ' . $function_id . ' to have storage in '
                    . ($statements_analyzer?->getFilePath() ?? $checked_file_path ?? 'an unknown file'),
            );
        }

        return $storage;
    }

    /**
     * Like getStorage(), but null for a function without storage
     *
     * @param non-empty-lowercase-string $function_id
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function findStorage(
        ?StatementsAnalyzer $statements_analyzer,
        string $function_id,
        ?string $root_file_path = null,
        ?string $checked_file_path = null,
    ): ?FunctionStorage {
        if ($function_id[0] === '\\') {
            $function_id = substr($function_id, 1);
        }

        if (isset(self::$stubbed_functions[$function_id])) {
            return self::$stubbed_functions[$function_id];
        }

        $file_storage = null;

        if ($statements_analyzer) {
            $root_file_path = $statements_analyzer->getRootFilePath();
            $checked_file_path = $statements_analyzer->getFilePath();

            $file_storage = $this->file_storage_provider->get($root_file_path);

            $function_analyzer = $statements_analyzer->getFunctionAnalyzer($function_id);

            if ($function_analyzer !== null) {
                $function_id = $function_analyzer->getFunctionId();

                if (isset($file_storage->functions[$function_id])) {
                    return $file_storage->functions[$function_id];
                }
            }

            // closures can be returned here
            if (isset($file_storage->functions[$function_id])) {
                return $file_storage->functions[$function_id];
            }

            // a file analysed because another one includes it sees its own functions first too
            if ($checked_file_path !== $root_file_path) {
                $checked_file_storage = $this->file_storage_provider->get($checked_file_path);

                if (isset($checked_file_storage->functions[$function_id])) {
                    return $checked_file_storage->functions[$function_id];
                }
            }
        } elseif ($root_file_path !== null) {
            $file_storage = $this->file_storage_provider->get($root_file_path);
        }

        if (!$root_file_path || !$checked_file_path) {
            if ($this->reflection->hasFunction($function_id)) {
                return $this->reflection->getFunctionStorage($function_id);
            }

            return null;
        }

        if ($this->reflection->hasFunction($function_id)) {
            return $this->reflection->getFunctionStorage($function_id);
        }

        if (!isset($file_storage->declaring_function_ids[$function_id])) {
            if ($checked_file_path !== $root_file_path) {
                $file_storage = $this->file_storage_provider->get($checked_file_path);

                if (isset($file_storage->functions[$function_id])) {
                    return $file_storage->functions[$function_id];
                }
            }

            return null;
        }

        $declaring_file_path = $file_storage->declaring_function_ids[$function_id];

        $declaring_file_storage = $this->file_storage_provider->get($declaring_file_path);

        return $declaring_file_storage->functions[$function_id] ?? null;
    }

    /**
     * Like getStorage(), for looking up a function referenced in a file outside of analysis (e.g. by the language
     * server). Storage of builtin functions is only registered lazily during analysis, which may not have happened
     * in this process, and never for functions only known from the callmap (e.g. of extensions not loaded here).
     *
     * @param non-empty-lowercase-string $function_id
     */
    public function getStorageForSymbolLookup(string $function_id, ?string $file_path): FunctionStorage
    {
        try {
            return $this->getStorage(null, $function_id, $file_path, $file_path);
        } catch (UnexpectedValueException $e) {
            // a function declared for the file whose storage is missing is broken, not just unregistered
            if ($file_path !== null
                && isset($this->file_storage_provider->get($file_path)->declaring_function_ids[$function_id])
            ) {
                throw $e;
            }

            return $this->reflection->createFunctionStorage($function_id) ?? throw $e;
        }
    }

    /**
     * Whether a string names a native function, a stubbed one or one declared in code the file can see
     */
    public function isNameOfAFunction(string $name, ?string $file_path): bool
    {
        if (InternalCallMapHandler::inCallMap($name)) {
            return true;
        }

        $function_id = strtolower($name);

        if ($function_id !== '' && $function_id[0] === '\\') {
            $function_id = substr($function_id, 1);
        }

        if (isset(self::$stubbed_functions[$function_id])) {
            return true;
        }

        return $file_path !== null
            && $this->file_storage_provider->has($file_path)
            && isset($this->file_storage_provider->get($file_path)->declaring_function_ids[$function_id]);
    }

    /**
     * Whether a function is a native one with several signatures, of which its storage has only the first
     */
    public function hasSeveralSignatures(string $function_id, FunctionStorage $storage): bool
    {
        return $storage->builtin
            && !$this->hasStubbedFunction($function_id)
            && count(InternalCallMapHandler::getCallablesFromCallMap($function_id) ?? []) > 1;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addGlobalFunction(string $function_id, FunctionStorage $storage): void
    {
        self::$stubbed_functions[strtolower($function_id)] = $storage;
    }

    /**
     * Makes a function that scanned code (not a stub) declares known in every file, if the functions of that code are.
     * A polyfill of a native function must not replace the native signature (and its purity), whether the analysed
     * version has the function or predates it: PHP skips the polyfill where the function exists. The polyfill is still
     * known through its file.
     */
    public function addGlobalFunctionOfCode(
        string $function_id,
        FunctionStorage $storage,
        string $file_path,
        Codebase $codebase,
    ): void {
        if (($codebase->all_functions_global
                || ($codebase->register_autoload_files && !$this->hasStubbedFunction($function_id)))
            && !InternalCallMapHandler::isNativeFunction($function_id)
            && !$this->isDeclaredInAnotherCodeFile($function_id, $file_path, $codebase->scanner)
        ) {
            $this->addGlobalFunction($function_id, $storage);
        }
    }

    /**
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public function removeGlobalFunctionsOfFile(FileStorage $file_storage): void
    {
        foreach ($file_storage->functions as $function_id => $_) {
            $function_id_lc = strtolower($function_id);

            // a stub may have replaced the function
            if ((self::$stubbed_functions[$function_id_lc] ?? null)?->location?->file_path
                === $file_storage->file_path
            ) {
                unset(self::$stubbed_functions[$function_id_lc]);
            }
        }
    }

    /**
     * The global functions of the storage of a file that was scanned again become those of its new storage
     *
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public function replaceGlobalFunctions(FileStorage $replaced, FileStorage $file_storage): void
    {
        foreach ($replaced->functions as $function_id => $storage) {
            $function_id_lc = strtolower($function_id);

            if (isset($file_storage->functions[$function_id])
                && (self::$stubbed_functions[$function_id_lc] ?? null) === $storage
            ) {
                self::$stubbed_functions[$function_id_lc] = $file_storage->functions[$function_id];
            }
        }
    }

    /**
     * Whether scanned PHP code (a project or autoloaded file, not a stub) declares the function, as
     * a polyfill of a native function does. The native storage (a stub or the runtime's reflection)
     * usually takes precedence over such a declaration, so the scanned files are asked directly.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function isDeclaredInCode(string $function_id, Scanner $scanner): bool
    {
        $function_id = strtolower($function_id);

        foreach (FileStorageProvider::getAll() as $file_path => $file_storage) {
            if (isset($file_storage->functions[$function_id])
                && !$scanner->isStubFile($file_path)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a scanned file other than the given one, and not a stub, has given the global function its
     * declaration. Of the declarations of several files, the first one scanned is kept, as for classes.
     *
     * @psalm-capabilities read-props|read-globals
     */
    public function isDeclaredInAnotherCodeFile(string $function_id, string $file_path, Scanner $scanner): bool
    {
        $declaring_file_path = (self::$stubbed_functions[strtolower($function_id)] ?? null)?->location?->file_path;

        return $declaring_file_path !== null
            && $declaring_file_path !== $file_path
            && !$scanner->isStubFile($declaring_file_path);
    }

    /**
     * Adds the functions a scanning process declared. Of the declarations of several processes, the one in the
     * smallest path is kept, which is the one a single process keeps: it takes its files in path order.
     *
     * @param array<lowercase-string, FunctionStorage> $stubs
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public function addGlobalFunctions(array $stubs): void
    {
        foreach ($stubs as $function_id => $storage) {
            $file_path = $storage->location?->file_path;
            $kept_file_path = (self::$stubbed_functions[$function_id] ?? null)?->location?->file_path;

            if (!isset(self::$stubbed_functions[$function_id])
                || ($file_path !== null && $kept_file_path !== null && strcmp($file_path, $kept_file_path) < 0)
            ) {
                self::$stubbed_functions[$function_id] = $storage;
            }
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function hasStubbedFunction(string $function_id): bool
    {
        return isset(self::$stubbed_functions[strtolower($function_id)]);
    }

    /**
     * @return array<lowercase-string, FunctionStorage>
     * @psalm-external-mutation-free
     */
    public function getAllStubbedFunctions(): array
    {
        return self::$stubbed_functions;
    }

    /**
     * @param lowercase-string $function_id
     */
    public function functionExists(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
    ): bool {
        if ($this->existence_provider->has($function_id)) {
            $function_exists = $this->existence_provider->doesFunctionExist($statements_analyzer, $function_id);

            if ($function_exists !== null) {
                return $function_exists;
            }
        }

        if ($this->reflection->hasFunction($function_id)) {
            return true;
        }

        $file_storage = $this->file_storage_provider->get($statements_analyzer->getRootFilePath());

        if (isset($file_storage->declaring_function_ids[$function_id])) {
            // PHP skips a polyfill of a function it has: findStorage() gives the native one to the files including it
            if (InternalCallMapHandler::isNativeFunction($function_id)
                && isset($statements_analyzer->codebase->config->getPredefinedFunctions()[$function_id])
            ) {
                $this->reflection->registerFunction($function_id);
            }

            return true;
        }

        if (isset(self::$stubbed_functions[$function_id])) {
            return true;
        }

        if ($statements_analyzer->getFunctionAnalyzer($function_id) !== null) {
            return true;
        }

        $predefined_functions = $statements_analyzer->codebase->config->getPredefinedFunctions();

        if (isset($predefined_functions[$function_id])) {
            /** @psalm-suppress ArgumentTypeCoercion */
            if ($this->reflection->registerFunction($function_id) === false) {
                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * @param  non-empty-string         $function_name
     * @return non-empty-string
     */
    public function getFullyQualifiedFunctionNameFromString(string $function_name, StatementsSource $source): string
    {
        if ($function_name[0] === '\\') {
            $function_name = substr($function_name, 1);

            if ($function_name === '') {
                throw new UnexpectedValueException('Malformed function name');
            }

            return $function_name;
        }

        $function_name_lcase = strtolower($function_name);

        $aliases = $source->getAliases();

        $imported_function_namespaces = $aliases->functions;
        $imported_namespaces = $aliases->uses;

        if (str_contains($function_name, '\\')) {
            $function_name_parts = explode('\\', $function_name);
            $first_namespace = array_shift($function_name_parts);
            $first_namespace_lcase = strtolower($first_namespace);

            if (isset($imported_namespaces[$first_namespace_lcase])) {
                return $imported_namespaces[$first_namespace_lcase] . '\\' . implode('\\', $function_name_parts);
            }

            if (isset($imported_function_namespaces[$first_namespace_lcase])) {
                return $imported_function_namespaces[$first_namespace_lcase] . '\\' .
                    implode('\\', $function_name_parts);
            }
        } elseif (isset($imported_function_namespaces[$function_name_lcase])) {
            return $imported_function_namespaces[$function_name_lcase];
        }

        $namespace = $source->getNamespace();

        return ($namespace ? $namespace . '\\' : '') . $function_name;
    }

    /**
     * The aliases of the namespace that an offset of the file is in
     *
     * @psalm-mutation-free
     */
    public static function getNamespaceAliases(FileStorage $file_storage, int $offset): ?Aliases
    {
        $aliases = null;

        // in the order of the file
        foreach ($file_storage->namespace_aliases as $namespace_start => $namespace_aliases) {
            if ($namespace_start < $offset) {
                $aliases = $namespace_aliases;
            }
        }

        return $aliases;
    }

    /**
     * @return array<lowercase-string,FunctionStorage>
     */
    public function getMatchingFunctionNames(
        string $stub,
        int $offset,
        string $file_path,
        Codebase $codebase,
    ): array {
        if (str_starts_with($stub, '*')) {
            $stub = substr($stub, 1);
        }

        $fully_qualified = false;

        if (str_starts_with($stub, '\\')) {
            $fully_qualified = true;
            $stub = substr($stub, 1);
            $stub_namespace = '';
        } else {
            // functions can reference either the current namespace or root-namespaced
            // equivalents. We therefore want to make both candidates.
            [$stub_namespace, $stub] = explode('-', $stub);
        }

        /** @var array<lowercase-string, FunctionStorage> */
        $matching_functions = [];

        $file_storage = $this->file_storage_provider->get($file_path);

        $current_namespace_aliases = self::getNamespaceAliases($file_storage, $offset);

        // We will search all functions for several patterns. This will
        // be for all used namespaces, the global namespace and matched
        // used functions.
        $match_function_patterns = [
            $stub . '*',
        ];

        if ($stub_namespace) {
            $match_function_patterns[] = $stub_namespace . '\\' . $stub . '*';
        }

        if ($current_namespace_aliases) {
            foreach ($current_namespace_aliases->functions as $alias_name => $function_name) {
                if (str_starts_with($alias_name, $stub)) {
                    try {
                        $match_function_patterns[] = $function_name;
                    } catch (Exception) {
                    }
                }
            }

            if (!$fully_qualified) {
                foreach ($current_namespace_aliases->uses as $namespace_name) {
                    $match_function_patterns[] = $namespace_name . '\\' . $stub . '*';
                }
            }
        }

        $function_map = $file_storage->functions
            + $this->getAllStubbedFunctions()
            + $this->reflection->getFunctions()
            + $codebase->config->getPredefinedFunctions();

        foreach ($function_map as $function_name => $function) {
            foreach ($match_function_patterns as $pattern) {
                if (str_ends_with($pattern, '*')) {
                    $pattern_lc = strtolower($pattern);

                    if (!str_starts_with($function_name, rtrim($pattern_lc, '*'))) {
                        continue;
                    }
                } elseif ($function_name !== $pattern) {
                    continue;
                }
                if (is_bool($function)) {
                    /** @var callable-string $function_name */
                    if ($this->reflection->registerFunction($function_name) === false) {
                        continue;
                    }
                    $function = $this->reflection->getFunctionStorage($function_name);
                }

                if ($function->cased_name) {
                    $cased_name_parts = explode('\\', $function->cased_name);
                    $pattern_parts = explode('\\', $pattern);

                    if (substr(end($cased_name_parts), 0, 1) !== substr(end($pattern_parts), 0, 1)) {
                        continue;
                    }
                }

                /** @var lowercase-string $function_name */
                $matching_functions[$function_name] = $function;
            }
        }

        return $matching_functions;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function isVariadic(Codebase $codebase, string $function_id, string $file_path): bool
    {
        $file_storage = $codebase->file_storage_provider->get($file_path);

        if (!isset($file_storage->declaring_function_ids[$function_id])) {
            return false;
        }

        $declaring_file_path = $file_storage->declaring_function_ids[$function_id];

        $file_storage = $declaring_file_path === $file_path
            ? $file_storage
            : $codebase->file_storage_provider->get($declaring_file_path);

        return isset($file_storage->functions[$function_id]) && $file_storage->functions[$function_id]->variadic;
    }

    /**
     * @param ?list<Arg> $args
     * @return CapabilitySet
     */
    public function getCallMapFunctionCapabilities(
        ?StatementsAnalyzer $statements_analyzer,
        ?Context $context,
        Codebase $codebase,
        string $function_id,
        ?array $args,
        bool &$must_use = true,
    ): int {
        $function_id = strtolower($function_id);
        // a builtin whose stub says which templates its purity comes from is taken at its word
        // (calls resolve them, see FunctionCallAnalyzer); without a call, they count for their bounds
        $stub_storage = self::$stubbed_functions[$function_id] ?? null;

        if ($stub_storage !== null && $stub_storage->purity_from_templates !== []) {
            return $stub_storage->getWorstCaseCapabilities();
        }

        $listed_capabilities = ImpureFunctionsList::getCapabilities($function_id);

        if ($listed_capabilities !== Capabilities::NONE) {
            return $listed_capabilities;
        }

        // A builtin whose stub declares what it may do with a purity annotation (`@psalm-pure`, or the subscriber
        // functions of stubs/extensions/mongodb.phpstub: `@psalm-capabilities read-globals|write-globals`) is charged
        // exactly that, instead of what the guesses below make of it: all capabilities for a call without arguments,
        // or for a function returning void, write-refs for its by-reference parameters. ImpureFunctionsList, above,
        // still takes precedence. A stub writing through its by-reference parameters declares write-refs.
        if ($stub_storage !== null && $stub_storage->has_mutations_annotation) {
            return $stub_storage->capabilities;
        }

        $type_provider = $statements_analyzer?->node_data;
        // they call the __serialize()/__sleep() of the objects they are given
        if (($function_id === 'serialize' || $function_id === 'igbinary_serialize')
            && isset($args[0])
            && $type_provider
        ) {
            $serialize_type = $type_provider->getType($args[0]->value);

            if ($serialize_type && $serialize_type->canContainObjectType($codebase)) {
                return Capabilities::IO;
            }
        }

        // like class_exists(), they trigger the autoloader for a class name, unless told not to
        if ($function_id === 'class_implements' || $function_id === 'class_parents' || $function_id === 'class_uses') {
            $class_type = isset($args[0]) ? $type_provider?->getType($args[0]->value) : null;
            $autoload_type = isset($args[1]) ? $type_provider?->getType($args[1]->value) : null;

            return $class_type?->isObjectType() === true || $autoload_type?->isFalse() === true
                ? Capabilities::NONE
                : Capabilities::ALL;
        }

        if (str_starts_with($function_id, 'image')) {
            return Capabilities::IO;
        }

        if (str_starts_with($function_id, 'readline')) {
            return Capabilities::IO;
        }

        if (($function_id === 'var_export' || $function_id === 'print_r' || $function_id === 'highlight_string')
            // they print, unless they are told to return what they print
            && !(isset($args[1])
                && (($args[1]->value instanceof ConstFetch
                        && $args[1]->value->name->toLowerString() === 'true')
                    || $type_provider?->getType($args[1]->value)?->isTrue()))
        ) {
            return Capabilities::IO;
        }

        // the date functions read the clock when no timestamp is given, or a null one
        $reads_clock =
            /** @psalm-capabilities read-props */
            static function (int $offset) use ($args, $type_provider): bool {
                if (!isset($args[$offset])) {
                    return true;
                }

                $arg_type = $type_provider?->getType($args[$offset]->value);

                return $arg_type === null || $arg_type->isNullable() || $arg_type->hasMixed();
            };

        if (in_array($function_id, ['date', 'gmdate', 'idate', 'strtotime'], true) && $reads_clock(1)) {
            return Capabilities::TIME;
        }

        if (($function_id === 'localtime' || $function_id === 'getdate') && $reads_clock(0)) {
            return Capabilities::TIME;
        }

        // each of their arguments left out or null is taken from the clock
        if (($function_id === 'mktime' || $function_id === 'gmmktime')
            && ($reads_clock(0) || $reads_clock(1) || $reads_clock(2)
                || $reads_clock(3) || $reads_clock(4) || $reads_clock(5))
        ) {
            return Capabilities::TIME;
        }

        if ($function_id === 'assert') {
            $must_use = false;
            return Capabilities::NONE;
        }

        // they read only the current scope, like compact() and static::class
        if (in_array($function_id, ['func_num_args', 'func_get_args', 'get_defined_vars', 'get_called_class'], true)) {
            return Capabilities::NONE;
        }

        // they write the array they are given by reference only to move its internal pointer,
        // engine state that is not an effect (like where a generator is paused); a call made only
        // to move it is not unused either
        if (in_array($function_id, ['reset', 'end', 'next', 'prev'], true)) {
            $must_use = false;
            return Capabilities::NONE;
        }

        if ((
                $function_id === 'count'
                || $function_id === 'sizeof'
            )
            && isset($args[0]) && $type_provider
            && $statements_analyzer
            && $context
        ) {
            $var = $args[0]->value;
            $count_type = $type_provider->getType($var);

            if ($count_type) {
                $mutations = Capabilities::NONE;
                foreach ($count_type->getAtomicTypes() as $atomic_count_type) {
                    if ($atomic_count_type instanceof TNamedObject) {
                        $count_method_id = new MethodIdentifier(
                            $atomic_count_type->value,
                            'count',
                        );

                        try {
                            $storage = $codebase->methods->getStorage($count_method_id);
                        } catch (Exception) {
                            continue;
                        }
                        $mutations |= MethodCallPurityAnalyzer::getMethodCapabilities(
                            $statements_analyzer,
                            $var,
                            $storage,
                        );

                        $statements_analyzer->signalMutationOnlyInferred(
                            $storage->capabilities,
                            $storage,
                            MethodCallPurityAnalyzer::receiverAllowsInternalMutations(
                                $statements_analyzer,
                                $var,
                            ),
                        );
                    }
                }
                return $mutations;
            }
        }

        $function_callable = InternalCallMapHandler::getCallableFromCallMapById(
            $codebase,
            $function_id,
            $args ?: [],
            null,
        );

        if (!isset($function_callable->params) || ($args !== null && count($args) === 0)) {
            return Capabilities::ALL;
        }

        $must_use = $function_id !== 'array_map'
            || (isset($args[0]) && !$args[0]->value instanceof ClosureNode);

        $mutations = Capabilities::NONE;
        $writes_refs = false;
        foreach ($function_callable->params as $i => $param) {
            if ($type_provider && $param->type && $param->type->hasCallableType() && isset($args[$i])) {
                $arg_type = $type_provider->getType($args[$i]->value);

                // a closure literal: without what it does to the variables it captured by reference
                $argument_purity = $statements_analyzer
                    ? CallPurityResolver::getArgumentPurity($statements_analyzer, $args[$i])
                    : null;

                if ($argument_purity !== null && $statements_analyzer) {
                    $mutations |= CallPurityResolver::resolvePurity($argument_purity, $statements_analyzer);
                } elseif ($arg_type) {
                    foreach ($arg_type->getAtomicTypes() as $possible_callable) {
                        $possible_callable = CallableTypeComparator::getCallableFromAtomic(
                            $codebase,
                            $possible_callable,
                        );

                        if ($possible_callable) {
                            // a purity template the caller inherits its purity from requires nothing here
                            $mutations |= $statements_analyzer
                                ? CallPurityResolver::resolvePurity($possible_callable->purity, $statements_analyzer)
                                : $possible_callable->getCapabilities();
                        }
                    }
                }
            }

            if ($param->by_ref && isset($args[$i])) {
                $must_use = false;
                $writes_refs = true;
            }
        }

        // a function returning nothing is called for an effect: writing its by-reference arguments, or an unknown one
        if (!$writes_refs && $function_callable->return_type && $function_callable->return_type->isVoid()) {
            return Capabilities::ALL;
        }

        // what this costs depends on the argument: see ByRefArgumentAnalyzer
        return $writes_refs ? $mutations | Capabilities::WRITE_REFS : $mutations;
    }

    /**
     * @psalm-external-mutation-free
     */
    public static function clearCache(): void
    {
        self::$stubbed_functions = [];
    }
}
