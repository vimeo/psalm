<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\NodeTypeProvider;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use UnexpectedValueException;

use function array_key_first;
use function array_search;
use function arsort;
use function assert;
use function class_exists;
use function count;
use function dirname;
use function explode;
use function fclose;
use function fgets;
use function file_get_contents;
use function fopen;
use function function_exists;
use function intdiv;
use function interface_exists;
use function is_int;
use function is_string;
use function ltrim;
use function max;
use function min;
use function preg_match;
use function rtrim;
use function scandir;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stripslashes;
use function strpos;
use function strtolower;
use function substr;

use const PHP_VERSION;

/**
 * @internal
 *
 * Gets values from the call map array, which stores data about native functions and methods
 */
final class InternalCallMapHandler
{
    private const MIN_CALLMAP_VERSION = 70;
    private const MAX_CALLMAP_VERSION = 86;

    /** The versions of the callmap, from MIN_CALLMAP_VERSION to MAX_CALLMAP_VERSION */
    private const CALLMAP_VERSIONS = [70, 71, 72, 73, 74, 80, 81, 82, 83, 84, 85, 86];

    /** see keepsStateBetweenCalls() */
    private const STATEFUL_FUNCTIONS = ['strtok' => true, 'inflate_add' => true];

    private static ?int $loaded_php_major_version = null;
    private static ?int $loaded_php_minor_version = null;

    /**
     * @var non-empty-array<lowercase-string, array<int|string,string>>|null
     */
    private static ?array $call_map = null;

    /**
     * @var array<string, non-empty-list<TCallable>>|null
     */
    private static ?array $call_map_callables = [];

    /**
     * @var non-empty-array<string, non-empty-list<int>>|null
     */
    private static ?array $taint_sink_map = null;

    /**
     * The extension of each function and method, and of each class, of the callmaps loaded, by version
     *
     * @var array<int, array{array<string, string>, array<string, string>}>
     */
    private static array $extensions = [];

    /** @var array<lowercase-string, list<string>>|null */
    private static ?array $newest_param_names = null;

    /**
     * @var array<lowercase-string, array<int|non-empty-string, non-empty-string>>|null
     */
    private static ?array $taint_flow_map = null;

    /**
     * @var array<lowercase-string, non-empty-list<non-empty-string>>|null
     */
    private static ?array $taint_store_map = null;

    /**
     * @var array<lowercase-string, non-empty-list<non-empty-string>>|null
     */
    private static ?array $taint_callable_flow_map = null;

    /**
     * @var array<lowercase-string, non-empty-list<non-empty-string>>|null
     */
    private static ?array $taint_escape_map = null;

    /**
     * The callmap version (e.g. 80) each function/method missing from the oldest callmap first appears in
     *
     * @var ?array<lowercase-string, int>
     */
    private static ?array $callmap_introductions = null;

    /**
     * The callmaps of the versions that introduced a symbol missing from the callmap of the analysed version
     *
     * @var array<int, non-empty-array<string, array<int|string, string>>>
     */
    private static array $introducing_call_maps = [];

    /**
     * @var array<string, non-empty-list<TCallable>>
     */
    private static array $introducing_call_map_callables = [];

    /**
     * The methods the stubs of a PHP version declare, which are loaded from that version on
     *
     * @var array<lowercase-string, true>|null
     */
    private static ?array $versioned_stub_methods = null;

    /**
     * @param  list<PhpParser\Node\Arg>   $args
     */
    public static function getCallableFromCallMapById(
        Codebase $codebase,
        string $method_id,
        array $args,
        ?NodeDataProvider $nodes,
    ): TCallable {
        $possible_callables = self::getCallablesFromCallMap($method_id);

        if ($possible_callables === null) {
            throw new UnexpectedValueException(
                'Not expecting $function_param_options to be null for ' . $method_id,
            );
        }

        return self::getMatchingCallableFromCallMapOptions(
            $codebase,
            $possible_callables,
            $args,
            $nodes,
            $method_id,
        );
    }

    /**
     * @param  non-empty-list<TCallable>  $callables
     * @param  list<PhpParser\Node\Arg>                 $args
     */
    public static function getMatchingCallableFromCallMapOptions(
        Codebase $codebase,
        array $callables,
        array $args,
        ?NodeTypeProvider $nodes,
        string $method_id,
    ): TCallable {
        if (count($callables) === 1) {
            return $callables[0];
        }

        $matching_param_count_callable = null;
        $matching_coerced_param_count_callable = null;

        foreach ($callables as $possible_callable) {
            $possible_function_params = $possible_callable->params;

            assert($possible_function_params !== null);

            $all_args_match = true;
            $type_coerced = false;

            $last_param = count($possible_function_params)
                ? $possible_function_params[count($possible_function_params) - 1]
                : null;

            $mandatory_param_count = count($possible_function_params);

            foreach ($possible_function_params as $i => $possible_function_param) {
                if ($possible_function_param->is_optional) {
                    $mandatory_param_count = $i;
                    break;
                }
            }

            if ($mandatory_param_count > count($args) && !($last_param && $last_param->is_variadic)) {
                continue;
            }

            foreach ($args as $argument_offset => $arg) {
                if ($arg->name !== null) {
                    // a named argument is matched with the parameter of that name
                    $function_param = null;

                    foreach ($possible_function_params as $candidate_param) {
                        if ($candidate_param->name === $arg->name->name) {
                            $function_param = $candidate_param;
                            break;
                        }
                    }

                    // a variadic parameter of a builtin doesn't take unknown named arguments
                    if ($function_param === null) {
                        $all_args_match = false;
                        break;
                    }
                } elseif ($argument_offset >= count($possible_function_params)) {
                    if (!$last_param || !$last_param->is_variadic) {
                        $all_args_match = false;
                        break;
                    }

                    $function_param = $last_param;
                } else {
                    $function_param = $possible_function_params[$argument_offset];
                }

                $param_type = $function_param->type;

                if (!$param_type) {
                    continue;
                }

                if (!$nodes
                    || !($arg_type = $nodes->getType($arg->value))
                ) {
                    continue;
                }

                if ($arg_type->hasMixed()) {
                    continue;
                }

                if ($arg->unpack && !$function_param->is_variadic) {
                    if ($arg_type->hasArray()) {
                        /**
                         * @var TArray|TKeyedArray
                         */
                        $array_atomic_type = $arg_type->getArray();

                        if ($array_atomic_type instanceof TKeyedArray) {
                            $arg_type = $array_atomic_type->getGenericValueType();
                        } else {
                            $arg_type = $array_atomic_type->type_params[1];
                        }
                    }
                }

                $arg_result = new TypeComparisonResult();

                if (UnionTypeComparator::isContainedBy(
                    $codebase,
                    $arg_type,
                    $param_type,
                    true,
                    true,
                    $arg_result,
                ) || $arg_result->type_coerced) {
                    if ($arg_result->type_coerced) {
                        $type_coerced = true;
                    }

                    continue;
                }

                $all_args_match = false;
                break;
            }

            if (count($args) === count($possible_function_params)) {
                $matching_param_count_callable = $possible_callable;
            }

            if ($all_args_match && (!$type_coerced || $method_id === 'max' || $method_id === 'min')) {
                return $possible_callable;
            }

            if ($all_args_match) {
                $matching_coerced_param_count_callable = $possible_callable;
            }
        }

        if ($matching_coerced_param_count_callable) {
            return $matching_coerced_param_count_callable;
        }

        if ($matching_param_count_callable) {
            return $matching_param_count_callable;
        }

        // if we don't succeed in finding a match, set to the first possible and wait for issues below
        return $callables[0];
    }

    /**
     * @return non-empty-list<TCallable>|null
     */
    public static function getCallablesFromCallMap(string $function_id): ?array
    {
        $call_map_key = strtolower($function_id);

        $call_map = self::getCallMap();

        if (isset(self::$call_map_callables[$call_map_key])) {
            return self::$call_map_callables[$call_map_key];
        }

        if (!isset($call_map[$call_map_key])) {
            return null;
        }

        return self::$call_map_callables[$call_map_key] = self::createCallables($call_map, $call_map_key);
    }

    /**
     * The callables of a native method that the callmap of the analysed version doesn't have because a later PHP
     * version introduced it, from the callmap of that version: `ReflectionClass::isEnum()` of PHP 8.1 is a bool
     * under PHP 8.0 too, where it is only reachable in a branch guarded by the version
     *
     * @return non-empty-list<TCallable>|null
     */
    public static function getCallablesFromIntroducingCallMap(string $method_id): ?array
    {
        $call_map_key = strtolower($method_id);

        if (self::getIntroducingPhpVersionId($call_map_key) === null) {
            return null;
        }

        if (isset(self::$introducing_call_map_callables[$call_map_key])) {
            return self::$introducing_call_map_callables[$call_map_key];
        }

        // the stub of the version refines the callmap (a template in the return type), but is not loaded before
        if (self::isRefinedByAVersionedStub($call_map_key)) {
            return null;
        }

        /** @var array<lowercase-string, int> $introductions */
        $introductions = self::$callmap_introductions;
        $version = $introductions[$call_map_key];

        $introducing_call_map = self::$introducing_call_maps[$version] ??= self::getCallMap($version);

        return isset($introducing_call_map[$call_map_key])
            ? self::$introducing_call_map_callables[$call_map_key]
                = self::createCallables($introducing_call_map, $call_map_key)
            : null;
    }

    /**
     * Whether the stubs of a PHP version (`stubs/Php84.phpstub`) give the method a docblock return type, such as a
     * template, where the callmap has a native one
     */
    private static function isRefinedByAVersionedStub(string $method_id_lc): bool
    {
        if (self::$versioned_stub_methods === null) {
            self::$versioned_stub_methods = [];
            $finder = new NodeFinder();
            $parser = (new ParserFactory())->createForHostVersion();

            // scandir() rather than glob(), which doesn't list the files of a phar
            $stubs_dir = dirname(__DIR__, 4) . '/stubs';
            $stub_files = scandir($stubs_dir);

            foreach ($stub_files === false ? [] : $stub_files as $stub_file) {
                if (!preg_match('/^Php\d\d\.phpstub$/', $stub_file)) {
                    continue;
                }

                $stub_path = $stubs_dir . '/' . $stub_file;
                $stmts = (new NodeTraverser(new NameResolver()))->traverse(
                    $parser->parse((string) file_get_contents($stub_path)) ?? [],
                );

                foreach ($finder->findInstanceOf($stmts, ClassLike::class) as $class_like) {
                    if ($class_like->namespacedName === null) {
                        continue;
                    }

                    foreach ($class_like->getMethods() as $method) {
                        $doc_comment = $method->getDocComment()?->getText() ?? '';

                        // a parameter type it refines is narrower than the callmap's, which still accepts the arguments
                        if (!preg_match('/@(?:psalm-)?return\b/', $doc_comment)) {
                            continue;
                        }

                        self::$versioned_stub_methods[
                            strtolower($class_like->namespacedName->toString() . '::' . $method->name->name)
                        ] = true;
                    }
                }
            }
        }

        return isset(self::$versioned_stub_methods[$method_id_lc]);
    }

    /**
     * @param array<string, array<int|string, string>> $call_map
     * @return non-empty-list<TCallable>
     */
    private static function createCallables(array $call_map, string $call_map_key): array
    {
        $call_map_functions = [];
        $call_map_functions[] = $call_map[$call_map_key];

        for ($i = 1; $i < 10; ++$i) {
            if (!isset($call_map[$call_map_key . '\'' . $i])) {
                break;
            }

            $call_map_functions[] = $call_map[$call_map_key . '\'' . $i];
        }

        $possible_callables = [];

        foreach ($call_map_functions as $call_map_function_args) {
            assert(isset($call_map_function_args[0]) || isset($call_map_function_args[-1]));
            $return_type = Type::parseString($call_map_function_args[0] ?? $call_map_function_args[-1]);
            unset($call_map_function_args[0], $call_map_function_args[-1], $call_map_function_args[-2]);

            $function_params = [];

            $arg_offset = 0;

            /** @var array<string, string> $call_map_function_args */
            foreach ($call_map_function_args as $arg_name => $arg_type) {
                $by_reference = false;
                $optional = false;
                $variadic = false;

                if ($arg_name[0] === '&') {
                    $arg_name = substr($arg_name, 1);
                    $by_reference = true;
                }

                if (str_ends_with($arg_name, '=')) {
                    $arg_name = substr($arg_name, 0, -1);
                    $optional = true;
                }

                if (str_starts_with($arg_name, '...')) {
                    $arg_name = substr($arg_name, 3);
                    $variadic = true;
                }

                $param_type = Type::parseString($arg_type);

                $out_type = null;

                if ($by_reference && false !== $p = strpos($arg_name, ' ')) {
                    $refType = substr($arg_name, 0, $p);
                    $arg_name = substr($arg_name, $p + 1);
                    if ($refType === 'w') {
                        $out_type = $param_type;
                        $param_type = Type::getMixed();
                    }
                }

                $function_param = new FunctionLikeParameter(
                    $arg_name,
                    $by_reference,
                    $param_type,
                    $param_type,
                    null,
                    null,
                    $optional,
                    false,
                    $variadic,
                );

                if ($out_type) {
                    $function_param->out_type = $out_type;
                }

                if ($arg_name === 'haystack') {
                    $function_param->expect_variable = true;
                }

                if (isset(self::$taint_sink_map[$call_map_key][$arg_offset])) {
                    $function_param->sinks = self::$taint_sink_map[$call_map_key][$arg_offset];
                }

                $function_param->signature_type = null;

                $function_params[] = $function_param;

                $arg_offset++;
            }

            $possible_callables[] = new TCallable($function_params, $return_type);
        }

        return $possible_callables;
    }

    /**
     * Gets the method/function call map
     *
     * Entries retain their compact disk format: [0] ?? [-1] is the analysis return type.
     * [-1] is the signature; [-2] marks tentative signatures or confirmed absence.
     * Only string keys describe parameters.
     *
     * With $version it is the callmap of that PHP version (`81`), read apart from the one of the analysed version.
     *
     * @return non-empty-array<string, array<int|string, string>>
     * @psalm-assert !null self::$taint_sink_map
     * @psalm-assert !null self::$call_map
     * @psalm-suppress UnresolvableInclude
     * @psalm-external-mutation-free
     */
    public static function getCallMap(?int $version = null): array
    {
        if ($version !== null) {
            /** @var non-empty-array<lowercase-string, array<int|string, string>> */
            return require(dirname(__DIR__, 4) . "/dictionaries/CallMap_$version.php");
        }

        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        $analyzer_major_version = $codebase->getMajorAnalysisPhpVersion();
        $analyzer_minor_version = $codebase->getMinorAnalysisPhpVersion();

        if (self::$call_map !== null
            && $analyzer_major_version === self::$loaded_php_major_version
            && $analyzer_minor_version === self::$loaded_php_minor_version
        ) {
            return self::$call_map;
        }

        $analyzer_version_int = self::getCallMapVersion($analyzer_major_version, $analyzer_minor_version);

        /** @var non-empty-array<lowercase-string, array<int|string, string>> */
        $call_map = require(dirname(__DIR__, 4) . "/dictionaries/CallMap_$analyzer_version_int.php");

        self::$call_map = $call_map;
        // the callables of the CallMap of another version
        self::$call_map_callables = [];

        assert(!empty(self::$call_map));

        self::$loaded_php_major_version = $analyzer_major_version;
        self::$loaded_php_minor_version = $analyzer_minor_version;

        /**
         * @var non-empty-array<string, non-empty-list<int>>
         */
        $taint_map_data = require(dirname(__DIR__, 4) . '/dictionaries/InternalTaintSinkMap.php');

        $taint_map = [];
        foreach ($taint_map_data as $key => $value) {
            $cased_key = strtolower($key);
            $taint_map[$cased_key] = $value;
        }

        self::$taint_sink_map = $taint_map;

        return self::$call_map;
    }

    /**
     * @psalm-pure
     */
    private static function getCallMapVersion(int $major_version, int $minor_version): int
    {
        return min(self::MAX_CALLMAP_VERSION, max(self::MIN_CALLMAP_VERSION, (int) ($major_version . $minor_version)));
    }

    /**
     * The extensions declaring a builtin function (`mb_strlen`) or class (`PDO`) in the PHP versions from the lowest
     * composer.json allows ($lowest_composer_php_version_id, see Config::getLowestComposerPhpVersionIdOf()) to the
     * analysed one, as reflection names them (`mbstring`, `zend opcache`), each with the
     * lowest of these versions (as an id) it is part of. A symbol can move: `random_int()` is part of `standard` until
     * PHP 8.1, of `random` from 8.2. A class belongs to the extension of most of its methods: some come from others
     * (`PDO::sqliteCreateFunction()` from `pdo_sqlite`). The stub image of the analysed version may not build an
     * extension yet (zmq for PHP 8.6): its symbols then take their extension from the nearest version whose image
     * builds it. A symbol no callmap has (`zstd_compress()`) takes the extension of the stub of stubs/extensions
     * declaring it.
     *
     * @return array<string, int>
     */
    public static function getExtensions(
        string $function_or_class,
        bool $is_class,
        ?int $lowest_composer_php_version_id,
    ): array {
        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        $analysis_version = self::getCallMapVersion(
            $codebase->getMajorAnalysisPhpVersion(),
            $codebase->getMinorAnalysisPhpVersion(),
        );
        $lowest_version_id = min(
            $codebase->analysis_php_version_id,
            $lowest_composer_php_version_id ?? $codebase->analysis_php_version_id,
        );
        $lowest_version = self::getCallMapVersion(
            intdiv($lowest_version_id, 10_000),
            intdiv($lowest_version_id, 100) % 100,
        );

        $key = strtolower(ltrim($function_or_class, '\\'));
        $map = $is_class ? 1 : 0;

        $extensions = [];
        foreach (self::CALLMAP_VERSIONS as $version) {
            if ($version < $lowest_version || $version > $analysis_version) {
                continue;
            }

            $extension = self::getVersionExtensions($version)[$map][$key] ?? null;
            if ($extension === null && $version === $analysis_version) {
                $index = (int) array_search($version, self::CALLMAP_VERSIONS, true);
                for ($distance = 1; $extension === null && $distance < count(self::CALLMAP_VERSIONS); $distance++) {
                    foreach ([$index - $distance, $index + $distance] as $other_index) {
                        $other_version = self::CALLMAP_VERSIONS[$other_index] ?? null;
                        if ($other_version !== null) {
                            $extension ??= self::getVersionExtensions($other_version)[$map][$key] ?? null;
                        }
                    }
                }
            }

            if ($extension !== null && !isset($extensions[$extension])) {
                $extensions[$extension] = intdiv($version, 10) * 10_000 + $version % 10 * 100;
            }
        }

        if ($extensions === []) {
            $location = $is_class
                ? ($codebase->classlike_storage_provider->has($key)
                    ? $codebase->classlike_storage_provider->get($key)->location
                    : null)
                : ($codebase->functions->getAllStubbedFunctions()[$key] ?? null)?->location;
            $extension = $location !== null ? $codebase->config->getExtensionOfStub($location->file_path) : null;
            if ($extension !== null) {
                $extensions[$extension] = $lowest_version_id;
            }
        }

        return $extensions;
    }

    /**
     * The extension of each function and method, and of each class, of the callmap of a version
     *
     * @return array{array<string, string>, array<string, string>}
     * @psalm-suppress UnresolvableInclude
     */
    private static function getVersionExtensions(int $version): array
    {
        if (isset(self::$extensions[$version])) {
            return self::$extensions[$version];
        }

        /** @var array<string, string> $function_extensions */
        $function_extensions = require(dirname(__DIR__, 4) . "/dictionaries/autogen/CallMapExtensions_$version.php");

        $method_counts = [];
        foreach ($function_extensions as $method_id => $extension) {
            $separator = strpos($method_id, '::');
            if ($separator !== false) {
                $class = substr($method_id, 0, $separator);
                $method_counts[$class][$extension] = ($method_counts[$class][$extension] ?? 0) + 1;
            }
        }

        $class_extensions = [];
        foreach ($method_counts as $class => $counts) {
            arsort($counts);
            $class_extensions[$class] = array_key_first($counts);
        }

        return self::$extensions[$version] = [$function_extensions, $class_extensions];
    }

    /** The reflected native or tentative return type, independent of analysis overrides. */
    public static function getSignatureReturnType(string $method_id): ?Union
    {
        $entry = self::getCallMap()[strtolower($method_id)] ?? null;
        return isset($entry[-1]) ? Type::parseString($entry[-1]) : null;
    }

    /**
     * @return 'native'|'tentative'|'none'|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getReturnTypeKind(string $method_id): ?string
    {
        $entry = self::getCallMap()[strtolower($method_id)] ?? null;
        if (isset($entry[-2])) {
            return match ($entry[-2]) {
                'tentative' => 'tentative',
                'none' => 'none',
                default => throw new UnexpectedValueException('Invalid return type kind for ' . $method_id),
            };
        }

        return isset($entry[-1]) ? 'native' : null;
    }

    /**
     * Makes the taints of the parameters of the builtin function or method $function_id that its return value holds
     * flow into it (see dictionaries/InternalTaintFlowMap.php), except those it can't carry (see
     * dictionaries/InternalTaintEscapeMap.php), as `@psalm-flow` and `@psalm-taint-escape` do for the builtins of the
     * stubs.
     */
    public static function addReturnTaintFlows(FunctionLikeStorage $storage, string $function_id): void
    {
        foreach (self::getReturnTaintFlows($function_id, $storage->params) as $offset => $path_type) {
            $storage->return_source_params[$offset] = $path_type;
        }

        self::addTaintStoreFlows($storage, $function_id);
        self::addCallableTaintFlows($storage, $function_id);

        $storage->removed_taints |= self::getReturnRemovedTaints($function_id);
    }

    /**
     * Makes the builtin function or method $function_id write into the keyed stores or read from them as
     * dictionaries/InternalTaintStoreMap.php says (see TaintStore)
     *
     * @return bool whether it does
     */
    public static function addTaintStoreFlows(FunctionLikeStorage $storage, string $function_id): bool
    {
        if (self::$taint_store_map === null) {
            /** @var array<lowercase-string, non-empty-list<non-empty-string>> */
            self::$taint_store_map = require(dirname(__DIR__, 4) . '/dictionaries/InternalTaintStoreMap.php');
        }

        $flows = self::$taint_store_map[strtolower($function_id)] ?? [];
        foreach ($flows as $flow) {
            $parsed_flow = TaintFlowAnnotation::parse($flow);
            if (is_string($parsed_flow)) {
                throw new UnexpectedValueException($parsed_flow . ' in the keyed store flows of ' . $function_id);
            }

            TaintStore::addFlow($storage, $parsed_flow);
        }

        return $flows !== [];
    }

    /**
     * Makes the builtin function or method $function_id call the callables given to its parameters with what its other
     * parameters are given, and return what they return, as dictionaries/InternalTaintCallableFlowMap.php says
     */
    public static function addCallableTaintFlows(FunctionLikeStorage $storage, string $function_id): void
    {
        if (self::$taint_callable_flow_map === null) {
            /** @var array<lowercase-string, non-empty-list<non-empty-string>> */
            self::$taint_callable_flow_map = require(
                dirname(__DIR__, 4) . '/dictionaries/InternalTaintCallableFlowMap.php'
            );
        }

        foreach (self::$taint_callable_flow_map[strtolower($function_id)] ?? [] as $annotation) {
            $flow = TaintFlowAnnotation::parse($annotation);
            if (is_string($flow)) {
                throw new UnexpectedValueException($flow . ' in the callable flows of ' . $function_id);
            }

            $callable_offset = null;
            if ($flow->kind === TaintFlowAnnotation::CALLABLE_ARGUMENTS) {
                $callable_offset = self::getAnalysedParamOffset($function_id, (string) $flow->callable_param, $storage);
                if ($callable_offset === null) {
                    continue;
                }
            } elseif ($flow->kind !== TaintFlowAnnotation::RETURN) {
                throw new UnexpectedValueException('Only callable and return flows can be in the callable flows of '
                    . $function_id);
            }

            foreach ($flow->sources as $source) {
                // what the callables given to the parameter return
                $returns = str_ends_with($source, '()');
                $offset = self::getAnalysedParamOffset(
                    $function_id,
                    $returns ? substr($source, 0, -2) : $source,
                    $storage,
                );
                if ($offset === null) {
                    continue;
                }

                if ($callable_offset === null) {
                    if ($returns) {
                        $storage->return_source_callable_params[$offset] = $flow->path_type;
                    } else {
                        $storage->return_source_params[$offset] = $flow->path_type;
                    }
                } elseif ($returns) {
                    $storage->callable_param_argument_callable_sources[$callable_offset][$offset] = $flow->path_type;
                } else {
                    $storage->callable_param_argument_sources[$callable_offset][$offset] = $flow->path_type;
                }
            }
        }
    }

    /**
     * The offset of the parameter of the builtin $function_id the newest PHP version names $newest_name, or null if
     * the analysed version has none (see getAnalysedParamName())
     *
     * @psalm-capabilities read-props|read-globals|write-globals|io
     */
    private static function getAnalysedParamOffset(
        string $function_id,
        string $newest_name,
        FunctionLikeStorage $storage,
    ): ?int {
        $name = self::getAnalysedParamName($function_id, $newest_name, $storage->params);

        foreach ($storage->params as $offset => $param) {
            if ($param->name === $name) {
                return $offset;
            }
        }

        return null;
    }

    /**
     * Whether the calls of the builtin function $function_id can return data given to its other calls: strtok() goes
     * on through the string it was given last, inflate_add() through the data given with the same context.
     *
     * @psalm-pure
     */
    public static function keepsStateBetweenCalls(string $function_id): bool
    {
        return isset(self::STATEFUL_FUNCTIONS[strtolower($function_id)]);
    }

    /**
     * The offsets, among $params, of the parameters of the builtin function or method $function_id whose taints
     * flow into its return value => the type of the path they flow through (see dictionaries/InternalTaintFlowMap.php)
     *
     * @param array<int, FunctionLikeParameter> $params
     * @return array<int, string>
     * @psalm-capabilities read-props|read-globals|write-globals|io
     */
    public static function getReturnTaintFlows(string $function_id, array $params): array
    {
        if (self::$taint_flow_map === null) {
            /** @var array<lowercase-string, array<int|non-empty-string, non-empty-string>> */
            self::$taint_flow_map = require(dirname(__DIR__, 4) . '/dictionaries/InternalTaintFlowMap.php');
        }

        $flows = [];
        foreach (self::$taint_flow_map[strtolower($function_id)] ?? [] as $key => $value) {
            // a parameter flows as an argument, or through the path its entry names
            [$param_name, $path_type] = is_int($key) ? [$value, 'arg'] : [$key, $value];
            $param_name = self::getAnalysedParamName($function_id, $param_name, $params);

            foreach ($params as $offset => $param) {
                if ($param->name === $param_name) {
                    $flows[$offset] = DecodingCalls::getDeclaredPathType($function_id, $path_type);
                }
            }
        }

        return $flows;
    }

    /**
     * The name $params, the parameters of the builtin $function_id in the analysed PHP version, give the parameter the
     * newest PHP version names $newest_name, which the taint maps use: PHP 8.0 renamed many (count_chars($input) is
     * count_chars($string) since), keeping their positions. Null if the analysed version has no such parameter.
     *
     * @param array<int, FunctionLikeParameter> $params
     * @psalm-capabilities read-props|read-globals|write-globals|io
     */
    public static function getAnalysedParamName(string $function_id, string $newest_name, array $params): ?string
    {
        foreach ($params as $param) {
            if ($param->name === $newest_name) {
                return $newest_name;
            }
        }

        $offset = array_search($newest_name, self::getNewestParamNames($function_id), true);

        return $offset !== false && isset($params[$offset]) ? $params[$offset]->name : null;
    }

    /**
     * The names of the parameters of the builtin $function_id in the newest PHP version, for the builtins the taint
     * maps name parameters of. They are read line by line from the callmap of that version, which var_export()
     * writes, rather than loaded with the rest of it.
     *
     * @return list<string>
     * @psalm-capabilities read-globals|write-globals|io
     */
    public static function getNewestParamNames(string $function_id): array
    {
        if (self::$newest_param_names === null) {
            $root = dirname(__DIR__, 4) . '/dictionaries/';
            /** @var array<lowercase-string, mixed> $taint_functions */
            $taint_functions = (require($root . 'InternalTaintFlowMap.php'))
                + (require($root . 'InternalTaintByRefFlowMap.php'))
                + (require($root . 'InternalTaintCallableFlowMap.php'));

            self::$newest_param_names = [];
            $file = fopen($root . 'CallMap_' . self::MAX_CALLMAP_VERSION . '.php', 'rb');
            assert($file !== false);
            $function = null;
            while (($line = fgets($file)) !== false) {
                if (preg_match("/^  '((?:[^'\\\\]|\\\\.)*)' => $/", rtrim($line, "\n"), $matches)
                    && isset($matches[1])
                ) {
                    $function = strtolower(stripslashes($matches[1]));
                    $function = isset($taint_functions[$function]) ? $function : null;
                    if ($function !== null) {
                        self::$newest_param_names[$function] = [];
                    }
                } elseif ($function !== null
                    && preg_match("/^    '((?:[^'\\\\]|\\\\.)*)' => /", $line, $matches)
                    && isset($matches[1])
                ) {
                    // without the &, w, =, ... of InternalCallMapHandler::getCallablesFromCallMap()
                    $arg_name = rtrim(ltrim(stripslashes($matches[1]), '&.'), '=');
                    $space = strpos($arg_name, ' ');
                    self::$newest_param_names[$function][] = $space === false
                        ? $arg_name
                        : substr($arg_name, $space + 1);
                }
            }
            fclose($file);
        }

        return self::$newest_param_names[strtolower($function_id)] ?? [];
    }

    /**
     * The taints the value the builtin function or method $function_id returns can't carry (see
     * dictionaries/InternalTaintEscapeMap.php).
     *
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public static function getReturnRemovedTaints(string $function_id): int
    {
        if (self::$taint_escape_map === null) {
            /** @var array<lowercase-string, non-empty-list<non-empty-string>> */
            self::$taint_escape_map = require(dirname(__DIR__, 4) . '/dictionaries/InternalTaintEscapeMap.php');
        }

        $removed_taints = 0;
        foreach (self::$taint_escape_map[strtolower($function_id)] ?? [] as $taint) {
            if ($taint[0] !== '~') {
                $removed_taints |= TaintKind::TAINT_NAMES[$taint];

                continue;
            }

            $kept_taints = 0;
            foreach (explode('|', substr($taint, 1)) as $kept_taint) {
                $kept_taints |= TaintKind::TAINT_NAMES[$kept_taint];
            }

            $removed_taints |= TaintKind::ALL & ~$kept_taints;
        }

        return $removed_taints;
    }

    /**
     * The taints the parameter at $offset of the builtin function or method $function_id must not be given
     * (see dictionaries/InternalTaintSinkMap.php).
     *
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals
     */
    public static function getParamTaintSinks(string $function_id, int $offset): int
    {
        self::getCallMap();

        return self::$taint_sink_map[strtolower($function_id)][$offset] ?? 0;
    }

    /**
     * @psalm-external-mutation-free
     */
    public static function inCallMap(string $key): bool
    {
        return isset(self::getCallMap()[strtolower($key)]);
    }

    /**
     * The `analysis_php_version_id` that introduced a native function or method (`class::method`)
     * which is missing from the callmap of the analysed version, or null when it is available there
     * or its introduction cannot be dated.
     *
     * The version is the first callmap the key appears in (dictionaries/CallMapIntroductions.php). Only
     * symbols of extensions bundled with PHP are dated: the callmaps are generated with PECL
     * extensions (swoole, redis, mongodb, ...) whose versions are unrelated to the PHP version.
     * Such symbols are only reachable through the runtime's reflection, which tells a bundled
     * extension apart by its version matching PHP's own.
     */
    public static function getIntroducingPhpVersionId(string $key): ?int
    {
        $key = strtolower($key);

        if (isset(self::getCallMap()[$key]) || !self::isBundledWithPhp($key)) {
            return null;
        }

        if (self::$callmap_introductions === null) {
            /** @var array<lowercase-string, int> */
            $introductions = require(dirname(__DIR__, 4) . '/dictionaries/CallMapIntroductions.php');
            self::$callmap_introductions = $introductions;
        }

        // a key already in the oldest callmap predates the callmaps and cannot be dated
        $version = self::$callmap_introductions[$key] ?? null;
        if ($version === null) {
            return null;
        }

        $php_version_id = intdiv($version, 10) * 10_000 + ($version % 10) * 100;

        return ProjectAnalyzer::getInstance()->getCodebase()->analysis_php_version_id < $php_version_id
            ? $php_version_id
            : null;
    }

    /**
     * Whether $function_id is a native function in the analysed PHP version, or one a later version introduces
     */
    public static function isNativeFunction(string $function_id): bool
    {
        return self::inCallMap($function_id) || self::getIntroducingPhpVersionId($function_id) !== null;
    }

    private static function isBundledWithPhp(string $key): bool
    {
        try {
            if (str_contains($key, '::')) {
                $class = explode('::', $key)[0];
                // don't autoload (and so run) project code
                if (!class_exists($class, false) && !interface_exists($class, false)) {
                    return false;
                }
                $extension = (new ReflectionClass($class))->getExtension();
            } else {
                if (!function_exists($key)) {
                    return false;
                }
                $extension = (new ReflectionFunction($key))->getExtension();
            }
        } catch (ReflectionException) {
            return false;
        }

        return $extension !== null && $extension->getVersion() === PHP_VERSION;
    }
}
