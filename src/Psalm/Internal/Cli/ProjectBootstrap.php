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
use Psalm\Internal\TypeReport\TypeReport;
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
     * @param CacheMode $mode of the caches the options keep in the cache directory
     */
    public static function initProviders(
        array $options,
        Config $config,
        string $current_dir,
        CacheMode $mode = CacheMode::Persistent,
    ): Providers {
        if (self::shouldRunTaintAnalysis($options)) {
            // the storage caches are keyed on it
            $config->run_taint_analysis = true;
        }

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
        bool $run_taint_analysis,
    ): ProjectAnalyzer {
        $find_unused_code = self::shouldFindUnusedCode($options, $config);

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
            $find_unused_code,
            self::shouldFindUnusedVariables($options, $config),
            $run_taint_analysis,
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
        $find_unused_code = false;
        if (isset($options['find-dead-code'])) {
            $options['find-unused-code'] = $options['find-dead-code'] === 'always' ? 'always' : 'auto';
        }

        if (isset($options['find-unused-code'])) {
            if ($options['find-unused-code'] === 'always') {
                $find_unused_code = 'always';
            } else {
                $find_unused_code = 'auto';
            }
        } elseif ($config->find_unused_code) {
            $find_unused_code = 'auto';
        }

        return $find_unused_code;
    }

    /**
     * @psalm-mutation-free
     */
    private static function shouldFindUnusedVariables(array $options, Config $config): bool
    {
        return isset($options['find-unused-variables'])
            || isset($options['find-unused-code'])
            || isset($options['find-dead-code'])
            || $config->find_unused_variables;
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
        bool $find_unused_variables,
        bool $run_taint_analysis,
    ): void {
        if (isset($options['generate-json-map']) && is_string($options['generate-json-map'])) {
            $project_analyzer->getCodebase()->store_node_types = true;
        }

        if (isset($options['type-report'])) {
            $project_analyzer->getCodebase()->analyzer->type_report = new TypeReport();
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

        if ($find_unused_variables) {
            $project_analyzer->getCodebase()->reportUnusedVariables();
        } else {
            // reportUnusedCode() turns it on
            $project_analyzer->getCodebase()->find_unused_variables = false;
        }

        if ($config->run_taint_analysis || $run_taint_analysis) {
            $project_analyzer->trackTaintedInputs();
        }

        if ($config->find_unused_psalm_suppress || isset($options['find-unused-psalm-suppress'])) {
            $project_analyzer->trackUnusedSuppressions();
        }
    }
}
