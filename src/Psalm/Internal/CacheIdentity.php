<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Config;
use Psalm\Config\FileFilter;
use ReflectionClass;
use SimpleXMLElement;

use function array_diff_key;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function ctype_xdigit;
use function dirname;
use function get_declared_classes;
use function get_declared_interfaces;
use function get_declared_traits;
use function get_defined_constants;
use function get_defined_functions;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_object;
use function ksort;
use function serialize;
use function sort;
use function strlen;
use function strpbrk;
use function var_export;

use const DIRECTORY_SEPARATOR;
use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;

/**
 * What the entries of each layer of the cache depend on, besides the contents of the file they are for: component
 * name => value, readable where it is short, else its hash. A run reads the entries of the runs that had the same
 * components.
 *
 * @internal
 */
final class CacheIdentity
{
    /**
     * The properties of Config that are no component, and why
     */
    public const NOT_IDENTITY = [
        'cache_directory' => 'where the caches are',
        'global_cache_directory' => 'where the caches are',
        'searched_cache_directory' => 'where the caches are',
        'cache_directory_initialized' => 'where the caches are',
        'read_only_cache' => 'whether the run writes to the caches',

        'array_cache' => 'whether the caches keep their items in memory',
        'use_igbinary' => 'the serializer, a component of every cache',
        'compressor' => 'the serializer, a component of every cache',
        'threads' => 'how the process runs',
        'scan_threads' => 'how the process runs',
        'force_jit' => 'how the process runs',
        'include_collector' => 'the files the process included',

        'long_scan_warning' => 'when the progress warns about a slow file',
        'debug_emitted_issues' => 'debug output',
        'config_warnings' => 'printed at the start',
        'config_issues' => 'the issues of the config itself, reported on every run',
        'min_type_coverage' => 'checked after the analysis',
        'report_to_shepherd' => 'where the results are sent after the analysis',
        'shepherd_endpoint' => 'where the results are sent after the analysis',
        'error_baseline' => 'applied to the issues after the analysis recorded them',

        'eventDispatcher' => 'the hooks of the plugins, whose files are a component',
        'plugins' => 'the instances of the plugins, whose files are a component',
        'filetype_scanners' => 'the classes of the custom scanners, whose files are a component',
        'filetype_analyzers' => 'the classes of the custom checkers, whose files are a component',
        'internal_stubs' => 'follows from the PHP version, the extensions and the scanned code',
        'extension_stub_paths' => 'follows from the extensions and the scanned code',
        'user_stub_paths' => 'the stubs the run visited, which the config and the plugins declare',
        'project_packages' => 'read from composer.json when the functions of the process are collected',
        'unrequired_package_paths' => 'follows from the packages of the project',
        'in_unrequired_package' => 'follows from the packages of the project',
        'composer_packages' => 'read from the composer.json of a package when a file of it is analysed',
        'project_vendor_dir' => 'memoized when a file of a package is analysed',

        'autoloaders' => 'the scan finds the classes of the project with them: each new one would empty the cache',
        'predefined_constants' => 'the bootstrap of the project defines some: each new one would empty the cache',
        'collected_constants' => 'the bootstrap of the project defines some: each new one would empty the cache',
        'predefined_functions' => 'the bootstrap of the project defines some: each new one would empty the cache',

        'hash' => 'the component psalm.xml',
        'source_filename' => 'the path of the config, whose contents are the component psalm.xml',
        'analysis_php_version' => 'the component php',
        'configured_php_version' => 'the component php, unless an option overrides it',

        'project_files' => 'declared in psalm.xml, and holds the files on the disk: each new one would empty the cache',
        'extra_files' => 'declared in psalm.xml, and holds the files on the disk: each new one would empty the cache',
        'taint_analysis_ignored_files' => 'declared in psalm.xml, and holds the files on the disk',
    ];

    /**
     * The settings a run may change after it opened its caches, and why
     */
    private const CHANGED_BY_A_RUN = [
        'config.hide_external_errors' => 'ProjectAnalyzer::checkPaths() sets it for the files it is given',
        'config.php_extensions' => 'Config::visitStubFiles() enables random from the PHP version, a component',
    ];

    /** The settings that the scan doesn't read */
    private const ANALYSIS_ONLY = [
        'config.find_unused_code' => true,
        'config.find_unused_variables' => true,
        'config.find_unused_psalm_suppress' => true,
    ];

    /** A longer value is hashed */
    private const MAX_READABLE_LENGTH = 100;

    /**
     * @return array<string, string>
     */
    public static function ofConfig(Config $config): array
    {
        $components = [
            'php' => self::getAnalysisVersion($config),
            'psalm.xml' => $config->hash,
        ];

        foreach ((new ReflectionClass(Config::class))->getProperties() as $property) {
            if ($property->isStatic() || isset(self::NOT_IDENTITY[$property->name])) {
                continue;
            }

            $value = self::describe($property->getValue($config));
            $components['config.' . $property->name] = strlen($value) > self::MAX_READABLE_LENGTH
                ? hash('xxh128', $value)
                : $value;
        }

        return $components;
    }

    /**
     * The parsed statements: a run with other settings, packages or plugins reads them too
     *
     * @return array<string, string>
     */
    public static function ofStatements(Config $config): array
    {
        return [
            'parser' => PHP_PARSER_VERSION,
            'statements provider' => self::hashFiles([
                __DIR__ . DIRECTORY_SEPARATOR . 'Provider' . DIRECTORY_SEPARATOR . 'StatementsProvider.php',
            ]),
            'php' => self::getAnalysisVersion($config),
        ];
    }

    /**
     * The index of the library stubs, which Config::getLibraryStubs() makes with the parser of the running PHP
     *
     * @return array<string, string>
     */
    public static function ofLibraryStubs(): array
    {
        return [
            'parser' => PHP_PARSER_VERSION,
            'runtime' => self::getRuntimeVersion(),
            'config class' => self::hashFiles([dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Config.php']),
        ];
    }

    /**
     * The storages of files and class-likes
     *
     * @return array<string, string>
     */
    public static function ofStorages(Config $config, string $composer_lock): array
    {
        return array_diff_key(self::ofReferences($config, $composer_lock), self::ANALYSIS_ONLY);
    }

    /**
     * The references between files, and the issues the analysis recorded
     *
     * @return array<string, string>
     */
    public static function ofReferences(Config $config, string $composer_lock): array
    {
        $storage_dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Storage' . DIRECTORY_SEPARATOR;

        return [
            ...self::ofConfig($config),
            'runtime' => self::getRuntimeVersion(),
            'native symbols' => self::hashNativeSymbols(),
            'composer.lock' => hash('xxh128', $composer_lock),
            'plugins' => hash('xxh128', serialize($config->getPluginCacheDependencies())),
            'storage classes' => self::hashFiles([
                $storage_dir . 'FileStorage.php',
                $storage_dir . 'FunctionStorage.php',
                $storage_dir . 'FunctionLikeStorage.php',
                $storage_dir . 'ClassLikeStorage.php',
                $storage_dir . 'MethodStorage.php',
                $storage_dir . 'PropertyStorage.php',
                $storage_dir . 'PropertyHookStorage.php',
                $storage_dir . 'ClassConstantStorage.php',
                $storage_dir . 'EnumCaseStorage.php',
                $storage_dir . 'FunctionLikeParameter.php',
                $storage_dir . 'AttributeStorage.php',
                $storage_dir . 'AttributeArg.php',
                $storage_dir . 'Possibilities.php',
                $storage_dir . 'Assertion.php',
                $storage_dir . 'CustomMetadataTrait.php',
                $storage_dir . 'UnserializeMemoryUsageSuppressionTrait.php',
            ]),
        ];
    }

    /**
     * The settings that are not what they were when the components were taken, without those a run may change: with
     * any of them the caches hold what another config gives. None without components.
     *
     * @param array<string, string> $components
     * @return list<string>
     */
    public static function getChangedSettings(array $components, Config $config): array
    {
        if ($components === []) {
            return [];
        }

        $changed = [];
        foreach (self::ofConfig($config) as $name => $value) {
            if (isset($components[$name])
                && $components[$name] !== $value
                && !isset(self::CHANGED_BY_A_RUN[$name])
            ) {
                $changed[] = $name;
            }
        }

        return $changed;
    }

    /**
     * How the closest cache differs from the one with the components: the names, and the values where both are
     * readable, like `php (8.0, this run 7.4), config.level (1, this run 3), plugins`
     *
     * @param array<string, string> $components
     * @param list<array<string, string>> $others the first of the equally close ones counts
     * @return string|null null if there is no other cache
     * @psalm-pure
     */
    public static function describeClosest(array $components, array $others): ?string
    {
        $closest = null;
        $differences = [];
        foreach ($others as $other) {
            $names = [];
            foreach ($components + $other as $name => $_) {
                if (($components[$name] ?? null) !== ($other[$name] ?? null)) {
                    $names[] = $name;
                }
            }

            if ($closest === null || count($names) < count($differences)) {
                $closest = $other;
                $differences = $names;
            }
        }

        if ($closest === null) {
            return null;
        }

        // the files of another version of Psalm differ too, which says nothing more
        if (in_array('psalm', $differences, true)) {
            $differences = ['psalm'];
        }

        return implode(', ', array_map(
            static function (string $name) use ($components, $closest): string {
                $value = $components[$name] ?? null;
                $closest_value = $closest[$name] ?? null;

                return $value !== null && $closest_value !== null
                    && self::isReadable($value) && self::isReadable($closest_value)
                    ? $name . ' (' . $closest_value . ', this run ' . $value . ')'
                    : $name;
            },
            $differences,
        ));
    }

    /**
     * Neither a hash nor on several lines
     *
     * @psalm-pure
     */
    private static function isReadable(string $value): bool
    {
        return !(strlen($value) === 32 && ctype_xdigit($value)) && strpbrk($value, "\r\n") === false;
    }

    /**
     * @param array<string, string> $components
     * @psalm-pure
     */
    public static function digest(array $components): string
    {
        return hash('xxh128', serialize($components));
    }

    /**
     * @psalm-mutation-free
     */
    private static function getAnalysisVersion(Config $config): string
    {
        return $config->analysis_php_version ?? self::getRuntimeVersion();
    }

    /**
     * @psalm-pure
     */
    private static function getRuntimeVersion(): string
    {
        return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    }

    /**
     * @param non-empty-list<string> $paths
     */
    private static function hashFiles(array $paths): string
    {
        return hash('xxh128', serialize(Cache::hashFiles($paths)));
    }

    private static function describe(mixed $value): string
    {
        if (is_array($value)) {
            $items = '';
            /** @var mixed $item */
            foreach ($value as $key => $item) {
                $items .= ($items === '' ? '' : ', ') . var_export($key, true) . ' => ' . self::describe($item);
            }

            return '[' . $items . ']';
        }

        // psalm.xml declares it, and what it holds is the files on the disk that match
        if ($value instanceof FileFilter) {
            return '';
        }

        if ($value instanceof SimpleXMLElement) {
            $xml = (string) $value->asXML();
            // asXML() of what children() returns is the first element only
            foreach ($value as $element) {
                $xml .= (string) $element->asXML();
            }

            return $xml;
        }

        return is_object($value) ? $value::class . self::describe((array) $value) : var_export($value, true);
    }

    /**
     * What function_exists(), defined() and class_exists() find in PHP itself, which decides the branch of a
     * condition that a scan takes. The constants count by name: Psalm generalises the type of those whose value
     * depends on the environment.
     */
    private static function hashNativeSymbols(): string
    {
        $functions = get_defined_functions()['internal'];
        sort($functions);

        $constants = get_defined_constants(true);
        unset($constants['user']);
        $constants = array_keys(array_merge(...array_values($constants)));
        sort($constants);

        $classlikes = [];
        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $name) {
            $class = new ReflectionClass($name);
            if ($class->isInternal()) {
                $classlikes[$name] = array_keys($class->getConstants());
            }
        }
        ksort($classlikes);

        return hash('xxh128', serialize([$functions, $constants, $classlikes]));
    }
}
