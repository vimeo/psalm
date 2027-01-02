<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArrayFunctionArgumentsAnalyzer;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\NodeTypeProvider;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use ReflectionFunction;
use UnexpectedValueException;

use function array_any;
use function array_filter;
use function array_find;
use function array_keys;
use function array_map;
use function array_search;
use function array_slice;
use function array_unshift;
use function assert;
use function count;
use function dirname;
use function explode;
use function fclose;
use function fgets;
use function fopen;
use function function_exists;
use function in_array;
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
use function stripos;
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

    /** Extension and introduction version of opaque handles with no methods in the generated callmaps. */
    private const OPAQUE_CLASS_EXTENSIONS = [
        'curlhandle' => ['curl', 8_00_00],
        'curlmultihandle' => ['curl', 8_00_00],
        'curlsharehandle' => ['curl', 8_00_00],
        'curlsharepersistenthandle' => ['curl', 8_05_00],
        'gdfont' => ['gd', 8_01_00],
        'gdimage' => ['gd', 8_00_00],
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
     * The CallMaps loaded so far, by their version (e.g. 80): the tests switch between the PHP versions often
     *
     * @var array<int, non-empty-array<lowercase-string, array<int|string, string>>>
     */
    private static array $call_maps = [];

    /**
     * @var array<string, non-empty-list<TCallable>>|null
     */
    private static ?array $call_map_callables = [];

    /**
     * @var non-empty-array<string, non-empty-list<int>>|null
     */
    private static ?array $taint_sink_map = null;

    /**
     * The extension of each function (`strlen`) and class (`pdo::`) by the callmap version (e.g. 80) it applies from,
     * null from one that lacks the symbol
     *
     * @var array<string, array<int, string|null>>|null
     */
    private static ?array $extensions = null;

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
    ): TCallable {
        if (count($callables) === 1) {
            return $callables[0];
        }

        if ($args === []) {
            // the arguments may not be known: `max(...)` takes any number of them, not only an array
            return array_find(
                $callables,
                static function (TCallable $callable): bool {
                    $params = $callable->params ?? [];

                    return $params === []
                        || $params[0]->is_optional
                        || $params[count($params) - 1]->is_variadic;
                },
            ) ?? $callables[0];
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

        // if we don't succeed in finding a match, set to the first possible and wait for issues below
        $callable = self::findMatchingCallable($codebase, $callables, $args, $nodes, $unpacked_values)
            ?? $callables[0];

        // a list whose last items may be missing gives an argument list of each length, and the function returns
        // what the signature matching each of them returns
        foreach (self::getUnpackedValuesOfEachLength($unpacked_values) as $values_of_a_length) {
            $matching_callable = self::findMatchingCallable(
                $codebase,
                $callables,
                $args,
                $nodes,
                $values_of_a_length,
            );

            if ($matching_callable !== null && $matching_callable !== $callable) {
                $callable = $callable->replace(
                    $callable->params,
                    Type::combineUnionTypes($callable->return_type, $matching_callable->return_type, $codebase),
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
     * The values the arguments pass, each with the offset or the name of the parameter it is bound to, as the
     * validation of the arguments binds them. The type is null when it is not known.
     *
     * @param  list<PhpParser\Node\Arg>  $args
     * @param  array<int, list<Union>>  $unpacked_values
     * @return list<array{int|string, ?Union}>
     */
    private static function getPassedValues(
        Codebase $codebase,
        array $args,
        ?NodeTypeProvider $nodes,
        array $unpacked_values,
    ): array {
        $passed_values = [];

        foreach ($args as $argument_offset => $arg) {
            if (isset($unpacked_values[$argument_offset])) {
                foreach ($unpacked_values[$argument_offset] as $value_type) {
                    $passed_values[] = [count($passed_values), $value_type];
                }

                continue;
            }

            $arg_type = $nodes?->getType($arg->value);

            if ($arg_type && $arg->unpack) {
                $arg_type = ArrayFunctionArgumentsAnalyzer::getUnpackedValueType(
                    $codebase,
                    ArrayAnalyzer::getUnpackedType($codebase, $arg_type),
                );
            }

            $passed_values[] = [
                $arg->name->name ?? count($passed_values),
                $arg_type?->setPossiblyUndefined(false),
            ];
        }

        return $passed_values;
    }

    /**
     * The signature the arguments match, else the signatures taking a part of their values combined in one, else one
     * with as many parameters
     *
     * @param  non-empty-list<TCallable>  $callables
     * @param  list<PhpParser\Node\Arg>  $args
     * @param  array<int, list<Union>>  $unpacked_values
     */
    private static function findMatchingCallable(
        Codebase $codebase,
        array $callables,
        array $args,
        ?NodeTypeProvider $nodes,
        array $unpacked_values,
    ): ?TCallable {
        $passed_values = self::getPassedValues($codebase, $args, $nodes, $unpacked_values);

        $definite_value_count = count(array_filter(
            $passed_values,
            static fn(array $value): bool => !$value[1]?->possibly_undefined,
        ));

        $has_unknown_count = array_any(
            $args,
            static fn(PhpParser\Node\Arg $arg, int $offset): bool => $arg->unpack
                && !isset($unpacked_values[$offset]),
        );

        $same_count_callable = null;
        $possible_callables = [];

        foreach ($callables as $callable) {
            $params = $callable->params;
            assert($params !== null);

            $last_param = $params[count($params) - 1] ?? null;
            $variadic_param = $last_param?->is_variadic ? $last_param : null;

            $mandatory_param_count = 0;
            foreach ($params as $param) {
                if ($param->is_optional || $param->is_variadic) {
                    break;
                }
                $mandatory_param_count++;
            }

            if ($mandatory_param_count > $definite_value_count && !$has_unknown_count) {
                continue;
            }

            if (count($passed_values) === count($params)) {
                $same_count_callable = $callable;
            }

            $only_coerced = true;
            $split_params = [];

            foreach ($passed_values as $value_index => [$param_key, $value_type]) {
                // a variadic parameter of a builtin doesn't take unknown named arguments
                $param = is_string($param_key)
                    ? array_find($params, static fn(FunctionLikeParameter $param): bool => $param->name === $param_key)
                    : $params[$param_key] ?? $variadic_param;

                if ($param === null) {
                    continue 2;
                }

                if (!$param->type || !$value_type || $value_type->hasMixed()) {
                    continue;
                }

                // an optional parameter takes a value that may be undefined
                $param_type = $param->is_optional ? $param->type->setPossiblyUndefined(true) : $param->type;
                $comparison_result = new TypeComparisonResult();

                if (UnionTypeComparator::isContainedBy(
                    $codebase,
                    $value_type,
                    $param_type,
                    true,
                    true,
                    $comparison_result,
                )) {
                    continue;
                }

                if (!$comparison_result->type_coerced) {
                    // `0|array` has a part `array` takes, `bool` has one `false` is
                    if (!UnionTypeComparator::canBeContainedBy($codebase, $value_type, $param_type, true)
                        && !UnionTypeComparator::canBeContainedBy($codebase, $param->type, $value_type, true)
                    ) {
                        continue 2;
                    }

                    $only_coerced = false;
                }

                $split_params[$value_index] = $param;
            }

            if ($split_params === []) {
                return $callable;
            }

            // the first gives the combined signature its parameters
            if ($only_coerced) {
                array_unshift($possible_callables, [$callable, $split_params]);
            } else {
                $possible_callables[] = [$callable, $split_params];
            }
        }

        return $possible_callables === []
            ? $same_count_callable
            : self::combineCallables($codebase, $possible_callables);
    }

    /**
     * The signature of a call whose values go to one of several signatures: it returns what any of them does
     *
     * @param non-empty-list<array{TCallable, non-empty-array<int, FunctionLikeParameter>}> $callables each with its
     *     parameters taking only a part of a value, by the offset of the value
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function combineCallables(Codebase $codebase, array $callables): TCallable
    {
        [$first_callable, $first_split_params] = $callables[0];

        if (count($callables) === 1) {
            return $first_callable;
        }

        $return_type = null;
        $param_type = null;
        $split_values = [];

        foreach ($callables as [$callable, $split_params]) {
            $return_type = Type::combineUnionTypes($return_type, $callable->return_type, $codebase);
            $split_values += $split_params;

            foreach ($split_params as $split_param) {
                $param_type = Type::combineUnionTypes($param_type, $split_param->type, $codebase);
            }
        }

        $params = $first_callable->params ?? [];

        // with several values split, a combination of their parts may match no signature
        if (count($split_values) === 1) {
            foreach ($params as $offset => $param) {
                if (in_array($param, $first_split_params, true)) {
                    $params[$offset] = $param->setType($param_type);
                }
            }
        }

        return $first_callable->replace($params, $return_type);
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

        $possible_callables = [];

        // the other signatures of `max` are `max'1`, `max'2`...
        $key = $call_map_key;

        do {
            $call_map_function_args = $call_map[$key];
            assert(isset($call_map_function_args[0]) || isset($call_map_function_args[-1]));
            $return_type = Type::parseString($call_map_function_args[0] ?? $call_map_function_args[-1]);
            unset($call_map_function_args[0], $call_map_function_args[-1], $call_map_function_args[-2]);

            $function_params = [];
            $sinks = self::$taint_sink_map[$key] ?? self::$taint_sink_map[$call_map_key] ?? [];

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
                    is_optional: $optional,
                    is_variadic: $variadic,
                    out_type: $out_type,
                );

                if ($arg_name === 'haystack') {
                    $function_param->expect_variable = true;
                }

                $function_param->sinks = $sinks[count($function_params)] ?? 0;

                $function_params[] = $function_param;
            }

            $possible_callables[] = new TCallable($function_params, $return_type);
            $key = $call_map_key . '\'' . count($possible_callables);
        } while (isset($call_map[$key]));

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

        /**
         * @var non-empty-array<lowercase-string, array<int|string, string>>
         * @psalm-suppress ImpureStaticProperty Used for caching
         */
        $call_map = self::$call_maps[$analyzer_version_int]
            ?? require(dirname(__DIR__, 4) . "/dictionaries/CallMap_$analyzer_version_int.php");

        /** @psalm-suppress ImpureStaticProperty Used for caching */
        self::$call_maps[$analyzer_version_int] = $call_map;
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
     * PHP 8.1, of `random` from 8.2. Opaque handles with no callmap methods have explicit owners. The stub image of
     * the analysed version may not build an extension yet (zmq for PHP 8.6): its symbols then take their extension from
     * the nearest version whose image builds it. A symbol no callmap has (`zstd_compress()`) takes the extension of the
     * stub of stubs/extensions declaring it.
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
        $symbol = $is_class ? $key . '::' : $key;

        $extensions = [];
        foreach (self::CALLMAP_VERSIONS as $version) {
            if ($version < $lowest_version || $version > $analysis_version) {
                continue;
            }

            $extension = self::getExtensionInVersion($symbol, $version);
            if ($extension === null && $version === $analysis_version) {
                $index = (int) array_search($version, self::CALLMAP_VERSIONS, true);
                for ($distance = 1; $extension === null && $distance < count(self::CALLMAP_VERSIONS); $distance++) {
                    foreach ([$index - $distance, $index + $distance] as $other_index) {
                        $other_version = self::CALLMAP_VERSIONS[$other_index] ?? null;
                        if ($other_version !== null) {
                            $extension ??= self::getExtensionInVersion($symbol, $other_version);
                        }
                    }
                }
            }

            if ($extension !== null && !isset($extensions[$extension])) {
                $extensions[$extension] = intdiv($version, 10) * 10_000 + $version % 10 * 100;
            }
        }

        if ($extensions === [] && $is_class && isset(self::OPAQUE_CLASS_EXTENSIONS[$key])) {
            [$extension, $introduced] = self::OPAQUE_CLASS_EXTENSIONS[$key];
            if ($introduced <= $codebase->analysis_php_version_id
                && !self::canProjectDeclareOpaqueExtensionClass($codebase, $key)
            ) {
                return [$extension => max($introduced, $lowest_version_id)];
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

    /** @psalm-pure */
    public static function mentionsOpaqueExtensionClass(string $contents): bool
    {
        foreach (array_keys(self::OPAQUE_CLASS_EXTENSIONS) as $name) {
            if (stripos($contents, $name) !== false) {
                return true;
            }
        }

        return false;
    }

    /** @psalm-pure */
    public static function isOpaqueExtensionClass(string $name_lc): bool
    {
        return isset(self::OPAQUE_CLASS_EXTENSIONS[$name_lc]);
    }

    /**
     * @param lowercase-string $name_lc
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function canProjectDeclareOpaqueExtensionClass(Codebase $codebase, string $name_lc): bool
    {
        $scanned_files = $codebase->scanner->getScannedFiles();
        foreach (FileStorageProvider::getAll() as $storage) {
            if (isset($scanned_files[$storage->file_path])
                && (isset($storage->possible_opaque_class_declarations[$name_lc])
                    || isset($storage->possible_class_aliases[$name_lc])
                    || $storage->has_dynamic_class_alias)
            ) {
                return true;
            }
        }

        return false;
    }

    /** @param string $symbol a function (`strlen`) or a class (`pdo::`) */
    private static function getExtensionInVersion(string $symbol, int $version): ?string
    {
        if (self::$extensions === null) {
            /** @var array<string, array<int, string|null>> */
            self::$extensions = require(dirname(__DIR__, 4) . '/dictionaries/CallMapExtensions.php');
        }

        $extension = null;
        foreach (self::$extensions[$symbol] ?? [] as $since => $extension_since) {
            if ($since > $version) {
                break;
            }

            $extension = $extension_since;
        }

        return $extension;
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
                $callable_offset = self::getAnalysedParamOffset(
                    $function_id,
                    (string) $flow->callable_param,
                    $storage->params,
                );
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
                    $storage->params,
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
     * The offset among $params, the parameters of the builtin $function_id in the analysed PHP version, of the one the
     * newest PHP version names $newest_name, which the taint maps use: PHP 8.0 renamed many (count_chars($input) is
     * count_chars($string) since), keeping their positions. Null if the analysed version has no such parameter.
     *
     * @param array<int, FunctionLikeParameter> $params
     * @psalm-capabilities read-props|read-globals|write-globals|io
     */
    private static function getAnalysedParamOffset(string $function_id, string $newest_name, array $params): ?int
    {
        foreach ($params as $offset => $param) {
            if ($param->name === $newest_name) {
                return $offset;
            }
        }

        $offset = array_search($newest_name, self::getNewestParamNames($function_id), true);

        return $offset !== false && isset($params[$offset]) ? $offset : null;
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
            $offset = self::getAnalysedParamOffset($function_id, $param_name, $params);

            if ($offset !== null) {
                $flows[$offset] = DecodingCalls::getDeclaredPathType($function_id, $path_type);
            }
        }

        return $flows;
    }

    /**
     * The name the analysed PHP version gives the parameter (see getAnalysedParamOffset())
     *
     * @param array<int, FunctionLikeParameter> $params
     * @psalm-capabilities read-props|read-globals|write-globals|io
     */
    public static function getAnalysedParamName(string $function_id, string $newest_name, array $params): ?string
    {
        $offset = self::getAnalysedParamOffset($function_id, $newest_name, $params);

        return $offset !== null ? $params[$offset]->name : null;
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

        $separator = strpos($key, '::');
        $symbol = $separator === false ? $key : substr($key, 0, $separator + 2);
        $extension = self::getExtensionInVersion($symbol, $version) ?? '';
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
