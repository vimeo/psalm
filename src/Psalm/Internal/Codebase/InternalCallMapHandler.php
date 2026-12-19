<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Perf;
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
use ReflectionFunction;
use UnexpectedValueException;

use function array_filter;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_search;
use function array_slice;
use function arsort;
use function assert;
use function count;
use function dirname;
use function explode;
use function fclose;
use function fgets;
use function fopen;
use function function_exists;
use function intdiv;
use function is_int;
use function is_string;
use function ltrim;
use function max;
use function min;
use function preg_match;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stripslashes;
use function strpos;
use function strtolower;
use function substr;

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

    /**
     * The extensions of the callmaps that are part of php-src, so their symbols appear in the callmap of the PHP
     * version that introduced them
     */
    private const PHP_SRC_EXTENSIONS = [
        'bcmath' => true, 'core' => true, 'ctype' => true, 'curl' => true, 'date' => true, 'dom' => true,
        'ffi' => true, 'fileinfo' => true, 'filter' => true, 'ftp' => true, 'gd' => true, 'gmp' => true,
        'hash' => true, 'iconv' => true, 'intl' => true, 'json' => true, 'libxml' => true, 'mbstring' => true,
        'mysqli' => true, 'openssl' => true, 'pcntl' => true, 'pcre' => true, 'pdo' => true, 'pdo_mysql' => true,
        'pdo_pgsql' => true, 'pdo_sqlite' => true, 'pgsql' => true, 'phar' => true, 'posix' => true,
        'random' => true, 'readline' => true, 'reflection' => true, 'session' => true, 'simplexml' => true,
        'snmp' => true, 'soap' => true, 'sodium' => true, 'spl' => true, 'sqlite3' => true, 'standard' => true,
        'tidy' => true, 'tokenizer' => true, 'uri' => true, 'xml' => true, 'xmlreader' => true,
        'xmlwriter' => true, 'xsl' => true, 'zend opcache' => true, 'zlib' => true,
    ];

    /** The first callmap of the extensions PHP had before the callmaps did: opcache is in PHP since 5.5 */
    private const LATE_CALLMAP_EXTENSIONS = ['zend opcache' => 72];

    /** see keepsStateBetweenCalls() */
    private const STATEFUL_FUNCTIONS = ['strtok' => true, 'inflate_add' => true];

    private const MAX_UNPACKED_LENGTH_VARIANTS = 16;

    /** The PHP version of $call_map, without its patch number: 804 for PHP 8.4 */
    private static ?int $loaded_php_version = null;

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
     * Whether a value is accepted by a parameter, a coercion included
     *
     * @param-out bool $type_coerced
     */
    private static function isArgumentTypeMatching(
        Codebase $codebase,
        Union $arg_type,
        Union $param_type,
        bool &$type_coerced,
    ): bool {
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

            return true;
        }

        return false;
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

        // a sealed list unpacked as an argument stands for the values it holds
        $unpacked_values = [];

        foreach ($args as $argument_offset => $arg) {
            $values = $arg->unpack && $arg->name === null && $nodes
                ? ArgumentsAnalyzer::getUnpackedValues($codebase, $nodes->getType($arg->value))
                : null;

            if ($values !== null) {
                $unpacked_values[$argument_offset] = $values;
            }
        }

        [$matching_callable, $matching_param_count_callable] = self::findMatchingCallable(
            $codebase,
            $callables,
            $args,
            $nodes,
            $method_id,
            $unpacked_values,
        );

        // if we don't succeed in finding a match, set to the first possible and wait for issues below
        $callable = $matching_callable ?? $matching_param_count_callable ?? $callables[0];

        // a list whose last items may be missing gives an argument list of each length, and the function returns
        // what the signature matching each of them returns
        foreach (self::getUnpackedValuesOfEachLength($unpacked_values) as $values_of_a_length) {
            [$matching_callable, $matching_param_count_callable] = self::findMatchingCallable(
                $codebase,
                $callables,
                $args,
                $nodes,
                $method_id,
                $values_of_a_length,
            );
            $matching_callable ??= $matching_param_count_callable;

            if ($matching_callable !== null
                && $matching_callable !== $callable
                && $callable->return_type
                && $matching_callable->return_type
            ) {
                $callable = $callable->replace(
                    $callable->params,
                    Type::combineUnionTypes($callable->return_type, $matching_callable->return_type),
                );
            }
        }

        return $callable;
    }

    /**
     * @param array<int, list<Union>> $unpacked_values
     * @return list<array<int, list<Union>>>
     * @psalm-capabilities read-props
     */
    private static function getUnpackedValuesOfEachLength(array $unpacked_values): array
    {
        $variants = [[]];

        foreach ($unpacked_values as $argument_offset => $values) {
            $lengths = [];

            foreach ($values as $value_index => $value) {
                if ($value->possibly_undefined) {
                    $lengths[] = $value_index;
                }
            }

            if ($lengths === []) {
                $variants = array_map(
                    static fn(array $variant): array => $variant + [$argument_offset => $values],
                    $variants,
                );

                continue;
            }

            $lengths[] = count($values);

            if (count($variants) * count($lengths) > self::MAX_UNPACKED_LENGTH_VARIANTS) {
                Perf\Collector::cap('callmap.unpacked_length_variants');

                return [];
            }

            $new_variants = [];

            foreach ($variants as $variant) {
                foreach ($lengths as $length) {
                    $variant[$argument_offset] = array_map(
                        static fn(Union $value): Union => $value->setPossiblyUndefined(false),
                        array_slice($values, 0, $length),
                    );
                    $new_variants[] = $variant;
                }
            }

            $variants = $new_variants;
        }

        return count($variants) > 1 ? $variants : [];
    }

    /**
     * @param  non-empty-list<TCallable>  $callables
     * @param  list<PhpParser\Node\Arg>  $args
     * @param  array<int, list<Union>>  $unpacked_values
     * @return array{?TCallable, ?TCallable} the signature the arguments match, and one taking as many of them
     */
    private static function findMatchingCallable(
        Codebase $codebase,
        array $callables,
        array $args,
        ?NodeTypeProvider $nodes,
        string $method_id,
        array $unpacked_values,
    ): array {
        $matching_param_count_callable = null;
        $matching_coerced_param_count_callable = null;

        // the parameter each argument starts at and the arguments passed are worked out as the validation of the
        // arguments does
        $arg_param_offsets = [];
        $arg_count = 0;
        $definite_arg_count = 0;

        foreach (array_keys($args) as $argument_offset) {
            $arg_param_offsets[$argument_offset] = $arg_count;

            $values = $unpacked_values[$argument_offset] ?? null;

            if ($values === null) {
                $arg_count++;
                $definite_arg_count++;
                continue;
            }

            $arg_count += count($values);
            $definite_arg_count += count(array_filter(
                $values,
                static fn(Union $value): bool => !$value->possibly_undefined,
            ));
        }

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

            if ($mandatory_param_count > $definite_arg_count && !($last_param && $last_param->is_variadic)) {
                continue;
            }

            foreach ($args as $argument_offset => $arg) {
                $param_offset = $arg_param_offsets[$argument_offset];

                if (isset($unpacked_values[$argument_offset])) {
                    // each value is compared with the parameter it is bound to
                    foreach ($unpacked_values[$argument_offset] as $value_index => $value_type) {
                        $value_param = $possible_function_params[$param_offset + $value_index]
                            ?? ($last_param?->is_variadic ? $last_param : null);

                        if ($value_param === null) {
                            $all_args_match = false;
                            break 2;
                        }

                        if (!$value_param->type) {
                            continue;
                        }

                        // an optional parameter takes a value that may be undefined
                        $value_param_type = $value_param->is_optional
                            ? $value_param->type->setPossiblyUndefined(true)
                            : $value_param->type;

                        if (!self::isArgumentTypeMatching(
                            $codebase,
                            $value_type,
                            $value_param_type,
                            $type_coerced,
                        )) {
                            $all_args_match = false;
                            break 2;
                        }
                    }

                    continue;
                }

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
                } elseif ($param_offset >= count($possible_function_params)) {
                    if (!$last_param || !$last_param->is_variadic) {
                        $all_args_match = false;
                        break;
                    }

                    $function_param = $last_param;
                } else {
                    $function_param = $possible_function_params[$param_offset];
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

                if ($arg->unpack) {
                    $arg_type = ArrayAnalyzer::getUnpackedType($codebase, $arg_type);
                }

                if ($arg_type->hasMixed()) {
                    continue;
                }

                if ($arg->unpack && !$function_param->is_variadic && $arg_type->hasArray()) {
                    // what is not a sealed list gives a value of the type its items have
                    /**
                     * @var TArray|TKeyedArray
                     */
                    $array_atomic_type = $arg_type->getArray();

                    $arg_type = $array_atomic_type instanceof TKeyedArray
                        ? $array_atomic_type->getGenericValueType()
                        : $array_atomic_type->type_params[1];
                }

                if (!self::isArgumentTypeMatching($codebase, $arg_type, $param_type, $type_coerced)) {
                    $all_args_match = false;
                    break;
                }
            }

            if ($arg_count === count($possible_function_params)) {
                $matching_param_count_callable = $possible_callable;
            }

            if ($all_args_match && (!$type_coerced || $method_id === 'max' || $method_id === 'min')) {
                return [$possible_callable, null];
            }

            if ($all_args_match) {
                $matching_coerced_param_count_callable = $possible_callable;
            }
        }

        return [$matching_coerced_param_count_callable, $matching_param_count_callable];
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

                if (str_starts_with($arg_name, '&')) {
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

        self::$call_map_callables[$call_map_key] = $possible_callables;

        return $possible_callables;
    }

    /**
     * Gets the method/function call map
     *
     * Entries retain their compact disk format: [0] ?? [-1] is the analysis return type.
     * [-1] is the signature; [-2] marks tentative signatures or confirmed absence.
     * Only string keys describe parameters.
     *
     * @return non-empty-array<string, array<int|string, string>>
     * @psalm-assert !null self::$taint_sink_map
     * @psalm-assert !null self::$call_map
     * @psalm-suppress UnresolvableInclude
     * @psalm-external-mutation-free
     */
    public static function getCallMap(): array
    {
        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        $analyzer_version = intdiv($codebase->analysis_php_version_id, 100);

        if (self::$call_map !== null && $analyzer_version === self::$loaded_php_version) {
            return self::$call_map;
        }

        $analyzer_version_int = self::getCallMapVersion(
            $codebase->getMajorAnalysisPhpVersion(),
            $codebase->getMinorAnalysisPhpVersion(),
        );

        /** @var non-empty-array<lowercase-string, array<int|string, string>> */
        $call_map = require(dirname(__DIR__, 4) . "/dictionaries/CallMap_$analyzer_version_int.php");

        self::$call_map = $call_map;
        // the callables of the CallMap of another version
        self::$call_map_callables = [];

        self::$loaded_php_version = $analyzer_version;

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
     * symbols of the extensions of PHP_SRC_EXTENSIONS are dated: the callmaps are also generated with
     * PECL extensions (swoole, redis, mongodb, ...) whose versions are unrelated to the PHP version.
     */
    public static function getIntroducingPhpVersionId(string $key): ?int
    {
        $key = strtolower($key);

        if (isset(self::getCallMap()[$key])) {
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

        $extension = self::getVersionExtensions($version)[0][$key] ?? '';
        if (!isset(self::PHP_SRC_EXTENSIONS[$extension])
            || $version <= (self::LATE_CALLMAP_EXTENSIONS[$extension] ?? 0)
        ) {
            return null;
        }

        $codebase = ProjectAnalyzer::getInstance()->getCodebase();

        // without a stub or the runtime having it natively, Psalm only knows the function by its polyfills
        if (!str_contains($key, '::')
            && !(function_exists($key) && (new ReflectionFunction($key))->isInternal())
            && !$codebase->functions->hasStubbedFunction($key)
        ) {
            return null;
        }

        $php_version_id = intdiv($version, 10) * 10_000 + ($version % 10) * 100;

        return $codebase->analysis_php_version_id < $php_version_id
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

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$call_map_callables = [];
    }
}
