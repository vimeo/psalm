<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use Composer\Autoload\ClassLoader;
use Psalm\Config;
use Psalm\ErrorBaseline;
use Psalm\Exception\ConfigException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\CliUtils;
use Psalm\Internal\Composer;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Progress\Progress;
use Psalm\Report\ReportOptions;

use function array_key_exists;
use function file_exists;
use function in_array;
use function is_numeric;
use function is_string;

/**
 * The config, the providers and a configured ProjectAnalyzer, as `psalm` builds them from its options. Overlay
 * analysis builds them again in the same process where it cannot fork.
 *
 * @internal
 */
final class ProjectBootstrap
{
    /**
     * @param list<ClassLoader> $autoloaders
     * @throws ProjectBootstrapException if --error-level isn't a level
     */
    public static function loadConfig(
        ?string $path_to_config,
        string $current_dir,
        string $output_format,
        array $autoloaders,
        bool $run_taint_analysis,
        array $options,
    ): Config {
        $error_level = null;

        if (isset($options['error-level'])) {
            $error_level = is_numeric($options['error-level']) ? (int) $options['error-level'] : null;

            if (!in_array($error_level, [1, 2, 3, 4, 5, 6, 7, 8], true)) {
                throw new ProjectBootstrapException('--error-level expects a number from 1 to 8');
            }
        }

        $config = CliUtils::initializeConfig(
            $path_to_config,
            $current_dir,
            $output_format,
            $autoloaders,
            $run_taint_analysis,
        );

        if ($error_level !== null) {
            $config->level = $error_level;
        }

        CliUtils::initCachePhpVersion($options, $config);

        return $config;
    }

    /**
     * The options that the caches are keyed on: call it before they are opened
     *
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public static function writeOptionsToConfig(array $options, Config $config): void
    {
        if (self::shouldRunTaintAnalysis($options)) {
            // the storage caches are keyed on it
            $config->run_taint_analysis = true;
        }

        // the reference cache, which holds the issues, is keyed on these
        if (isset($options['find-unused-code']) || isset($options['find-dead-code'])) {
            $config->find_unused_code = true;
        }

        if (isset($options['find-unused-variables'])) {
            $config->find_unused_variables = true;
        }

        if (isset($options['find-unused-psalm-suppress'])) {
            $config->find_unused_psalm_suppress = true;
        }
    }

    /**
     * @param CacheMode $mode of the caches the options keep in the cache directory
     */
    public static function initProviders(
        array $options,
        Config $config,
        string $current_dir,
        CacheMode $mode = CacheMode::Persistent,
    ): Providers {
        self::writeOptionsToConfig($options, $config);

        if ($config->cache_directory === null || isset($options['i'])) {
            // no later run reads the references of this one
            $providers = new Providers(
                new FileProvider,
                new ParserCacheProvider($config, CacheMode::Memory),
                new FileStorageCacheProvider($config, Composer::getLockFile($current_dir), CacheMode::Memory),
                new ClassLikeStorageCacheProvider($config, Composer::getLockFile($current_dir), CacheMode::Memory),
            );
        } else {
            $file_cache = isset($options['no-file-cache']) ? CacheMode::Memory : $mode;
            $reflection_cache = isset($options['no-reflection-cache']) ? CacheMode::Memory : $mode;
            $providers = new Providers(
                new FileProvider,
                new ParserCacheProvider($config, $file_cache),
                new FileStorageCacheProvider($config, Composer::getLockFile($current_dir), $reflection_cache),
                new ClassLikeStorageCacheProvider($config, Composer::getLockFile($current_dir), $reflection_cache),
                isset($options['no-reference-cache'])
                    ? null
                    : new FileReferenceCacheProvider($config, Composer::getLockFile($current_dir), $mode),
                new ProjectCacheProvider($mode),
            );
        }
        return $providers;
    }

    /**
     * @param list<ReportOptions> $file_report_options
     * @param int<1, max> $threads
     * @param int<1, max> $scan_threads
     */
    public static function createProjectAnalyzer(
        array $options,
        Config $config,
        Providers $providers,
        ReportOptions $stdout_report_options,
        array $file_report_options,
        int $threads,
        int $scan_threads,
        Progress $progress,
        ?string $find_references_to,
    ): ProjectAnalyzer {
        $project_analyzer = new ProjectAnalyzer(
            $config,
            $providers,
            $stdout_report_options,
            $file_report_options,
            $threads,
            $scan_threads,
            $progress,
        );

        CliUtils::initPhpVersion($options, $config, $project_analyzer);

        self::configureProjectAnalyzer(
            $options,
            $config,
            $project_analyzer,
            $find_references_to,
            self::shouldFindUnusedCode($options, $config),
        );

        return $project_analyzer;
    }

    /**
     * The baseline that applies to a run: the one `--use-baseline` names or the config's, unless `--ignore-baseline`
     *
     * @return array<string,array<string,array{o:int, s: list<string>}>>
     * @throws ProjectBootstrapException if the option is not a path or the file is not a baseline
     */
    public static function readBaseline(array $options, Config $config): array
    {
        if (isset($options['use-baseline'])) {
            if (!is_string($options['use-baseline'])) {
                throw new ProjectBootstrapException('--use-baseline must be a string');
            }

            $config->error_baseline = $options['use-baseline'];
        }

        if ($config->error_baseline === null || $config->error_baseline === '' || isset($options['ignore-baseline'])) {
            return [];
        }

        return self::readBaselineFile($config->error_baseline);
    }

    /**
     * @return array<string,array<string,array{o:int, s: list<string>}>>
     * @throws ProjectBootstrapException if the file is missing or not a baseline, with what to do about it
     */
    public static function readBaselineFile(string $baseline_file_path, string $purpose = 'read'): array
    {
        try {
            return ErrorBaseline::read(
                new FileProvider,
                $baseline_file_path,
            );
        } catch (ConfigException $exception) {
            throw new ProjectBootstrapException(
                'Could not ' . $purpose . ' the baseline: ' . $exception->getMessage()
                    . '. ' . self::getBaselineHint($baseline_file_path),
                0,
                $exception,
            );
        }
    }

    /**
     * What to do about a baseline that can't be read
     */
    public static function getBaselineHint(string $baseline_file_path): string
    {
        return (file_exists($baseline_file_path) ? 'Fix it, or create it again' : 'Create it')
            . ' with --set-baseline=' . $baseline_file_path;
    }

    /**
     * @psalm-pure
     */
    public static function shouldRunTaintAnalysis(array $options): bool
    {
        return (isset($options['track-tainted-input'])
            || isset($options['security-analysis'])
            || isset($options['taint-analysis']));
    }

    /**
     * @return false|'always'|'auto'
     * @psalm-mutation-free
     */
    private static function shouldFindUnusedCode(array $options, Config $config): bool|string
    {
        if (!$config->find_unused_code) {
            return false;
        }

        return ($options['find-dead-code'] ?? $options['find-unused-code'] ?? null) === 'always' ? 'always' : 'auto';
    }

    /**
     * @param false|'always'|'auto' $find_unused_code
     */
    private static function configureProjectAnalyzer(
        array $options,
        Config $config,
        ProjectAnalyzer $project_analyzer,
        ?string $find_references_to,
        false|string $find_unused_code,
    ): void {
        if (isset($options['generate-json-map']) && is_string($options['generate-json-map'])) {
            $project_analyzer->getCodebase()->store_node_types = true;
        }

        if (array_key_exists('debug-by-line', $options)) {
            $project_analyzer->debug_lines = true;
        }

        if ($find_references_to !== null) {
            $project_analyzer->getCodebase()->collectLocations();
            $project_analyzer->show_issues = false;
        }

        if ($find_unused_code) {
            $project_analyzer->getCodebase()->reportUnusedCode($find_unused_code);
        }

        if ($config->find_unused_variables) {
            $project_analyzer->getCodebase()->reportUnusedVariables();
        }

        if ($config->run_taint_analysis) {
            $project_analyzer->trackTaintedInputs();
        }

        if ($config->find_unused_psalm_suppress) {
            $project_analyzer->trackUnusedSuppressions();
        }
    }
}
