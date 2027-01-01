<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Closure as ClosureNode;
use PhpParser\Node\Name;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\IncludedBodies;
use Psalm\Internal\Analyzer\SourceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Incremental\ReadRecorder;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\DynamicFunctionStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\FunctionExistenceProvider;
use Psalm\Internal\Provider\FunctionParamsProvider;
use Psalm\Internal\Provider\FunctionReturnTypeProvider;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\StatementsSource;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_any;
use function array_pop;
use function array_values;
use function count;
use function end;
use function explode;
use function in_array;
use function is_bool;
use function ltrim;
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
    private const AUTOLOADING_FUNCTIONS = [
        'class_exists',
        'interface_exists',
        'trait_exists',
        'enum_exists',
        'class_implements',
        'class_parents',
        'class_uses',
    ];

    /**
     * intl functions whose capabilities depend on their arguments: see getIntlCapabilities()
     */
    private const INTL_FUNCTIONS_READING_THEIR_ARGUMENTS = [
        'collator_create',
        'datefmt_create',
        'datefmt_format_object',
        'datefmt_set_calendar',
        'datefmt_set_timezone',
        'intlcal_create_instance',
        'intlcal_from_date_time',
        'intlgregcal_create_instance',
        'numfmt_create',
    ];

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
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs|read-globals|write-globals
     */
    public function getStorage(
        ?SourceAnalyzer $statements_analyzer,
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
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs|read-globals|write-globals
     */
    public function findStorage(
        ?SourceAnalyzer $statements_analyzer,
        string $function_id,
        ?string $root_file_path = null,
        ?string $checked_file_path = null,
    ): ?FunctionStorage {
        if ($function_id[0] === '\\') {
            $function_id = substr($function_id, 1);
        }

        ReadRecorder::globalFunction($function_id);

        if (isset(self::$stubbed_functions[$function_id])) {
            return self::$stubbed_functions[$function_id];
        }

        $checked_file_path = $statements_analyzer?->getFilePath() ?? $checked_file_path;

        if (!$checked_file_path || (!$statements_analyzer && !$root_file_path)) {
            return $this->reflection->hasFunction($function_id)
                ? $this->reflection->getFunctionStorage($function_id)
                : null;
        }

        // a file sees its own functions first (closures included), also when it is analysed because another includes it
        $checked_file_storage = $this->file_storage_provider->get($checked_file_path);

        if (isset($checked_file_storage->functions[$function_id])) {
            return $checked_file_storage->functions[$function_id];
        }

        [$declared_function, $may_be_native] = IncludedBodies::ask(
            'function ' . $function_id . ' of ' . $checked_file_path,
            $statements_analyzer?->getFileAnalyzer(),
            function (?FileAnalyzer $includer) use ($function_id, $root_file_path, $checked_file_storage): array {
                $root_file_storage = $this->file_storage_provider->get(
                    $includer?->getRootFilePath() ?? (string) $root_file_path,
                );

                if (isset($root_file_storage->functions[$function_id])) {
                    return [$root_file_storage->functions[$function_id], false, false];
                }

                // the root file may not know what a file it includes through a path only analysis tells declares
                $declared_function = $this->getDeclaredFunction($root_file_storage, $function_id)
                    ?? $this->getDeclaredFunction($checked_file_storage, $function_id);

                // PHP skips a polyfill in an included file, but only when the analysed version has the function
                $may_be_native = $declared_function === null || InternalCallMapHandler::inCallMap($function_id);
                $is_native = $may_be_native && $this->reflection->hasFunction($function_id);

                return [
                    $is_native ? null : $declared_function,
                    $may_be_native,
                    // only to compare: the body itself may register the function
                    $is_native,
                ];
            },
        );

        return $may_be_native && $this->reflection->hasFunction($function_id)
            ? $this->reflection->getFunctionStorage($function_id)
            : $declared_function;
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
        $function_id = strtolower(ltrim($name, '\\'));
        ReadRecorder::globalFunction($function_id);

        if (isset(self::$stubbed_functions[$function_id]) || InternalCallMapHandler::inCallMap($function_id)) {
            return true;
        }

        return $file_path !== null
            && $this->file_storage_provider->has($file_path)
            && $this->getDeclaredFunction($this->file_storage_provider->get($file_path), $function_id) !== null;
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
     * @psalm-capabilities read-globals|write-globals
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
        ReadRecorder::globalFunction($function_id);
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
     * @psalm-capabilities read-globals
     */
    public static function isGlobalFunction(string $function_id): bool
    {
        ReadRecorder::globalFunction($function_id);

        return isset(self::$stubbed_functions[strtolower($function_id)]);
    }

    /**
     * @psalm-capabilities read-globals
     */
    public function hasStubbedFunction(string $function_id): bool
    {
        return self::isGlobalFunction($function_id);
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
        ReadRecorder::globalFunction($function_id);

        if ($this->existence_provider->has($function_id)) {
            $function_exists = $this->existence_provider->doesFunctionExist($statements_analyzer, $function_id);

            if ($function_exists !== null) {
                return $function_exists;
            }
        }

        if ($this->reflection->hasFunction($function_id)) {
            return true;
        }

        if ($this->isDeclaredFor($statements_analyzer, $function_id)) {
            if (InternalCallMapHandler::inCallMap($function_id)) {
                // findStorage() gives it to the files that include a polyfill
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
            return $this->reflection->registerFunction($function_id) !== false;
        }

        return false;
    }

    /**
     * Whether the file being analysed, or the one including it, declares the function or includes a file that does
     */
    public function isDeclaredFor(StatementsAnalyzer $statements_analyzer, string $function_id): bool
    {
        $file_path = $statements_analyzer->getFilePath();

        return $this->getDeclaredFunction($this->file_storage_provider->get($file_path), $function_id) !== null
            || IncludedBodies::ask(
                'has function ' . $function_id,
                $statements_analyzer->getFileAnalyzer(),
                fn(FileAnalyzer $includer): bool => $this->getDeclaredFunction(
                    $this->file_storage_provider->get($includer->getRootFilePath()),
                    $function_id,
                ) !== null,
            );
    }

    /**
     * The function a file declares or reaches: null too if the file declaring it was scanned again without it, or
     * deleted, since this one was populated
     *
     * @psalm-capabilities read-props|read-globals
     */
    private function getDeclaredFunction(FileStorage $file_storage, string $function_id): ?FunctionStorage
    {
        $declaring_file_path = $file_storage->declaring_function_ids[$function_id] ?? null;

        return $declaring_file_path === null
            ? null
            : $this->file_storage_provider->find($declaring_file_path)->functions[$function_id] ?? null;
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

        $aliases = $source->getAliases();
        $name_parts = explode('\\', $function_name, 2);
        $first_part_lc = strtolower($name_parts[0]);

        // `use function` imports a function, not a namespace: it says nothing of a qualified name
        if (isset($name_parts[1])) {
            if (isset($aliases->uses[$first_part_lc])) {
                return $aliases->uses[$first_part_lc] . '\\' . $name_parts[1];
            }
        } elseif (isset($aliases->functions[$first_part_lc])) {
            return $aliases->functions[$first_part_lc];
        }

        $namespace = $source->getNamespace();

        return ($namespace ? $namespace . '\\' : '') . $function_name;
    }

    /**
     * PHP falls back to the global function only for an unqualified name that `use function` doesn't import
     *
     * @psalm-capabilities read-props
     */
    public static function canBeGlobalFunction(Name $name, StatementsSource $source): bool
    {
        return $name->isUnqualified()
            && !isset($source->getAliases()->functions[strtolower($name->getFirst())]);
    }

    /**
     * The function a call of $name calls, whether or not it exists: the function of the namespace or the imported one,
     * or the global one PHP falls back to. Its name has the casing of the code.
     *
     * @return non-empty-string
     */
    public function getCalledFunctionName(Name $name, StatementsAnalyzer $statements_analyzer): string
    {
        $written_name = $name->toString();

        if ($name->isFullyQualified()) {
            return $written_name;
        }

        $function_name = $this->getFullyQualifiedFunctionNameFromString($written_name, $statements_analyzer);

        return $function_name !== $written_name
            && self::canBeGlobalFunction($name, $statements_analyzer)
            && !$this->functionExists($statements_analyzer, strtolower($function_name))
                ? $written_name
                : $function_name;
    }

    /**
     * @return non-empty-lowercase-string
     */
    public function getCalledFunctionId(Name $name, StatementsAnalyzer $statements_analyzer): string
    {
        return strtolower($this->getCalledFunctionName($name, $statements_analyzer));
    }

    /**
     * The one of the global functions that a call of $name calls, if it calls one of them
     *
     * @param list<lowercase-string> $function_ids
     * @return non-empty-lowercase-string|null
     */
    public function getCalledFunctionAmong(
        Name $name,
        StatementsAnalyzer $statements_analyzer,
        array $function_ids,
    ): ?string {
        $written_name = $name->toLowerString();

        // only an import gives a global function another name: most calls need no resolution
        if (!in_array($written_name, $function_ids, true)
            && !isset($statements_analyzer->getAliases()->functions[$written_name])
        ) {
            return null;
        }

        $function_id = $this->getCalledFunctionId($name, $statements_analyzer);

        return in_array($function_id, $function_ids, true) ? $function_id : null;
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

        $aliases = self::getNamespaceAliases($file_storage, $offset);

        $stub_lc = strtolower($stub);
        $stub_parts = explode('\\', $stub);
        $first_char = substr(end($stub_parts), 0, 1);

        // the global namespace, the current one and the used ones are searched, and the functions imported
        $prefixes = [$stub_lc];
        $imported_functions = [];

        if ($stub_namespace) {
            $prefixes[] = strtolower($stub_namespace) . '\\' . $stub_lc;
        }

        if ($aliases && !$fully_qualified) {
            foreach ($aliases->uses as $namespace_name) {
                $prefixes[] = strtolower($namespace_name) . '\\' . $stub_lc;
            }

            foreach ($aliases->functions_flipped as $function_name => $alias) {
                if (str_starts_with(strtolower($alias), $stub_lc) && str_starts_with($alias, $first_char)) {
                    $imported_functions[$function_name] = true;
                }
            }
        }

        $function_map = $file_storage->functions
            + $this->getAllStubbedFunctions()
            + $this->reflection->getFunctions()
            + $codebase->config->getPredefinedFunctions();

        foreach ($function_map as $function_name => $function) {
            $is_imported = isset($imported_functions[$function_name]);

            if (!$is_imported
                && !array_any(
                    $prefixes,
                    static fn(string $prefix): bool => str_starts_with($function_name, $prefix),
                )
            ) {
                continue;
            }

            if (is_bool($function)) {
                /** @var callable-string $function_name */
                if ($this->reflection->registerFunction($function_name) === false) {
                    continue;
                }
                $function = $this->reflection->getFunctionStorage($function_name);
            }

            if (!$is_imported && $function->cased_name) {
                $cased_name_parts = explode('\\', $function->cased_name);

                if (substr(end($cased_name_parts), 0, 1) !== $first_char) {
                    continue;
                }
            }

            /** @var lowercase-string $function_name */
            $matching_functions[$function_name] = $function;
        }

        return $matching_functions;
    }

    /**
     * @param ?list<Arg> $args
     * @return CapabilitySet
     */
    public function getCallMapFunctionCapabilities(
        ?StatementsAnalyzer $statements_analyzer,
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

        if (in_array($function_id, self::INTL_FUNCTIONS_READING_THEIR_ARGUMENTS, true)) {
            return self::getIntlCapabilities($codebase, $function_id, $args, $statements_analyzer?->node_data);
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

        // they trigger the autoloader for a class name, unless told not to
        if (in_array($function_id, self::AUTOLOADING_FUNCTIONS, true)) {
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

        if (in_array($function_id, ['var_export', 'print_r', 'highlight_string'], true)
            // they print, unless they are told to return what they print
            && !(isset($args[1])
                && (AssertionFinder::isBoolLiteral($args[1]->value, true)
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

        if (($function_id === 'count' || $function_id === 'sizeof') && isset($args[0]) && $statements_analyzer) {
            return self::getCountCapabilities($statements_analyzer, $codebase, $args[0]->value);
        }

        if ($args === []) {
            return Capabilities::ALL;
        }

        $function_callable = InternalCallMapHandler::getCallableFromCallMapById(
            $codebase,
            $function_id,
            $args ?? [],
            null,
        );

        $params = $function_callable->params;

        if ($params === null) {
            return Capabilities::ALL;
        }

        $must_use = $function_id !== 'array_map'
            || (isset($args[0]) && !$args[0]->value instanceof ClosureNode);

        $mutations = Capabilities::NONE;
        $writes_refs = false;

        foreach ($args ?? [] as $i => $arg) {
            // the callback of array_udiff() comes after any number of arrays
            $param = ArgumentsAnalyzer::getParamOfArg($params, $arg, $i);

            if ($param === null) {
                continue;
            }

            if ($type_provider && $statements_analyzer && $param->type?->hasCallableType()) {
                // a closure literal: without what it does to the variables it captured by reference
                $argument_purity = CallPurityResolver::getArgumentPurity($statements_analyzer, $arg);

                if ($argument_purity !== null) {
                    $mutations |= CallPurityResolver::resolvePurity($argument_purity, $statements_analyzer);
                } else {
                    foreach ($type_provider->getType($arg->value)?->getAtomicTypes() ?? [] as $possible_callable) {
                        $possible_callable = CallableTypeComparator::getCallableFromAtomic(
                            $codebase,
                            $possible_callable,
                        );

                        if ($possible_callable) {
                            // a purity template the caller inherits its purity from requires nothing here
                            $mutations |= CallPurityResolver::resolvePurity(
                                $possible_callable->purity,
                                $statements_analyzer,
                            );
                        }
                    }
                }
            }

            if ($param->by_ref) {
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
     * What these intl functions read depends on their arguments, as the stub says for the methods they are aliases of
     *
     * @param value-of<self::INTL_FUNCTIONS_READING_THEIR_ARGUMENTS> $function_id
     * @param ?list<Arg> $args
     * @return CapabilitySet
     */
    private static function getIntlCapabilities(
        Codebase $codebase,
        string $function_id,
        ?array $args,
        ?NodeDataProvider $type_provider,
    ): int {
        $type_of = /** @psalm-capabilities read-props */ static function (
            int $offset,
            string $name,
        ) use (
            $args,
            $type_provider,
        ): Union {
            if ($args === null || array_any($args, static fn(Arg $arg): bool => $arg->unpack)) {
                return Type::getMixed();
            }

            $arg = ArgumentsAnalyzer::getArgByPositionOrName($args, $offset, $name);

            return $arg === null ? Type::getNull() : $type_provider?->getType($arg->value) ?? Type::getMixed();
        };

        $may_be_null = /** @psalm-capabilities read-props */ static function (
            int $offset,
            string $name,
        ) use ($type_of): bool {
            $type = $type_of($offset, $name);

            return $type->isNullable() || $type->hasMixed() || $type->isMixed(check_templates: true);
        };

        $default_if_null = /** @psalm-capabilities read-props */ static fn(int $offset, string $name): int
            => $may_be_null($offset, $name) ? Capabilities::READ_GLOBALS : Capabilities::NONE;

        // an empty locale is the default one
        $default_if_empty = static fn(Union $locale): int
            => UnionTypeComparator::isContainedBy($codebase, $locale, Type::getNonEmptyString())
                ? Capabilities::NONE
                : Capabilities::READ_GLOBALS;

        $is_calendar = static fn(Union $calendar): bool => UnionTypeComparator::isContainedBy(
            $codebase,
            $calendar,
            new Union([new TNamedObject('IntlCalendar')]),
        );

        return match ($function_id) {
            'collator_create', 'numfmt_create' => $default_if_empty($type_of(0, 'locale')),
            // a new calendar is set to the current time
            'datefmt_create' => Capabilities::TIME
                | $default_if_empty($type_of(0, 'locale'))
                | ($is_calendar($type_of(4, 'calendar')) ? Capabilities::NONE : $default_if_null(3, 'timezone')),
            'datefmt_set_calendar' => Capabilities::WRITE_PROPS
                | ($is_calendar($type_of(1, 'calendar')) ? Capabilities::NONE : Capabilities::TIME),
            'datefmt_set_timezone' => Capabilities::WRITE_PROPS | $default_if_null(1, 'timezone'),
            // the styles may be relative to the current date
            'datefmt_format_object' => $default_if_null(2, 'locale')
                | (UnionTypeComparator::isContainedBy(
                    $codebase,
                    $type_of(1, 'format'),
                    new Union([new TString(), new TNull()]),
                ) ? Capabilities::NONE : Capabilities::TIME),
            'intlcal_create_instance' => Capabilities::TIME
                | $default_if_null(0, 'timezone')
                | $default_if_null(1, 'locale'),
            // a string is parsed like the constructor of DateTime does
            'intlcal_from_date_time' => $default_if_null(1, 'locale')
                | (CastAnalyzer::mayBeString($type_of(0, 'datetime'))
                    ? Capabilities::READ_GLOBALS | Capabilities::TIME
                    : Capabilities::NONE),
            // the current time, or a date in the default timezone
            'intlgregcal_create_instance' => $default_if_null(0, 'timezoneOrYear')
                | $default_if_null(1, 'localeOrMonth')
                | ($may_be_null(2, 'day') ? Capabilities::TIME : Capabilities::NONE)
                | ($type_of(2, 'day')->isNull() ? Capabilities::NONE : Capabilities::READ_GLOBALS),
        };
    }

    /**
     * What `count($counted)` costs: what the count() method of each object that $counted may be does
     *
     * @return CapabilitySet
     */
    private static function getCountCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Expr $counted,
    ): int {
        $capabilities = Capabilities::NONE;
        $atomic_types = array_values(
            $statements_analyzer->node_data->getType($counted)?->getAtomicTypes() ?? [],
        );

        while (($atomic_type = array_pop($atomic_types)) !== null) {
            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = [...$atomic_types, ...CastAnalyzer::getTemplateBoundAtomics($atomic_type)];
                continue;
            }

            $split_types = CastAnalyzer::splitByIntersectedTemplate($atomic_type);

            if ($split_types !== null) {
                $atomic_types = [...$atomic_types, ...$split_types];
                continue;
            }

            $storage = $atomic_type instanceof TNamedObject
                ? self::getCountMethodStorage($codebase, $atomic_type)
                : null;

            if ($storage === null) {
                continue;
            }

            $capabilities |= MethodCallPurityAnalyzer::getMethodCapabilities($statements_analyzer, $counted, $storage);

            $statements_analyzer->signalMutationOnlyInferred(
                $storage->capabilities,
                $storage,
                MethodCallPurityAnalyzer::receiverAllowsInternalMutations($statements_analyzer, $counted),
            );
        }

        return $capabilities;
    }

    /**
     * The count() method of an object, inherited or not: of an intersection, that of the first type that has one
     *
     * @psalm-capabilities read-props
     */
    private static function getCountMethodStorage(Codebase $codebase, TNamedObject $type): ?MethodStorage
    {
        foreach ([$type, ...array_values($type->getIntersectionTypes())] as $part) {
            if (!$part instanceof TNamedObject || !$codebase->classlike_storage_provider->has($part->value)) {
                continue;
            }

            $method_id = $codebase->methods->getDeclaringMethodId(new MethodIdentifier($part->value, 'count'));

            if ($method_id !== null) {
                return $codebase->methods->getStorage($method_id);
            }
        }

        return null;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$stubbed_functions = [];
    }
}
