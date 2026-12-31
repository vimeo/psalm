<?php

declare(strict_types=1);

namespace Psalm\Internal\Init;

use Composer\Autoload\ClassLoader;
use DOMDocument;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Config\Creator;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\SecurityIssue;
use Psalm\PluginRegistrationSocket;
use SimpleXMLElement;
use Symfony\Component\Filesystem\Path;
use Throwable;

use function array_any;
use function array_diff;
use function array_diff_key;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function basename;
use function dirname;
use function file_get_contents;
use function in_array;
use function is_a;
use function is_file;
use function libxml_clear_errors;
use function libxml_get_errors;
use function libxml_use_internal_errors;
use function ltrim;
use function preg_replace;
use function realpath;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

use const DIRECTORY_SEPARATOR;

/**
 * What the plugins can't do to the config `psalm --init` creates. The rules are about what the loaded config does, as
 * the file has many ways to say the same thing. Only the ignored paths are read from the XML: the loaded config drops
 * those that don't exist yet. It runs the code of the project and of plugins: see InitWorker.
 *
 * @internal
 */
final class ConfigGuard
{
    /** The config without the changes of the plugins */
    private readonly Config $config;

    /** @var non-empty-list<string> the real paths of the project and of its source, if something names it */
    private readonly array $sources;

    /** @var array<string, string> what the config ignores without the plugins: see getIgnored() */
    private readonly array $ignored;

    /**
     * @param ?string $source_dir the directory given to `psalm --init`
     * @param non-empty-string $contents the config without the changes of the plugins
     * @param list<ClassLoader> $autoloaders
     */
    public function __construct(
        private readonly string $current_dir,
        private readonly ?string $source_dir,
        string $contents,
        private readonly array $autoloaders,
    ) {
        $this->config = Config::loadFromXML($current_dir, $contents);
        $this->config->setComposerClassLoader($autoloaders);
        $this->ignored = $this->getIgnored($contents);
        $this->sources = array_values(array_unique([
            $this->resolve('.'),
            ...array_map($this->resolve(...), Creator::getDeclaredPaths($current_dir, $source_dir)),
        ]));
    }

    /**
     * Loads the config with the classes and files it names, and says what is wrong with it, if anything
     *
     * @param non-empty-string $contents
     */
    public function findProblem(string $contents): ?string
    {
        try {
            $problem = self::findUnknownName($contents);
            if ($problem !== null) {
                return $problem;
            }

            $config = Config::loadFromXML($this->current_dir, $contents);
            $config->setComposerClassLoader($this->autoloaders);
            $version = $config->getPhpVersionFromConfig();
            if ($version !== null) {
                ProjectAnalyzer::checkPhpVersion($version);
            }

            $problem = $this->findForbiddenSetting($config)
                ?? $this->findOtherPlugins($config)
                ?? $this->findLoweredSecurityIssue($config)
                ?? $this->findLostSource($contents, $config);
            if ($problem !== null) {
                return $problem;
            }

            $codebase = new Codebase($config, new Providers(new FileProvider()));
            $config->loadPluginFiles($codebase, new PluginRegistrationSocket($config, $codebase));

            return isset(($config->getFiletypeScanners() + $config->getFiletypeAnalyzers())['php'])
                ? 'the scanner or the checker would replace the analysis of .php files'
                : null;
        } catch (Throwable $e) {
            // Config also lets through what PHP throws for a value it can't use
            return ($e->getPrevious() ?? $e)->getMessage();
        }
    }

    /**
     * config.xsd accepts the attributes it doesn't know, for the configs of other versions of Psalm
     *
     * @param non-empty-string $contents
     */
    private static function findUnknownName(string $contents): ?string
    {
        $schema = (string) preg_replace(
            '~<xs:anyAttribute [^>]*/>~',
            '',
            (string) file_get_contents(dirname(__DIR__, 4) . '/config.xsd'),
        );
        $use_internal_errors = libxml_use_internal_errors(true);
        $document = new DOMDocument();
        $is_valid = $document->loadXML($contents) && $document->schemaValidateSource($schema);
        $error = libxml_get_errors()[0] ?? null;
        libxml_clear_errors();
        libxml_use_internal_errors($use_internal_errors);

        return $is_valid
            ? null
            : (string) preg_replace('/\{[^}]*\}/', '', $error->message ?? 'the config is not valid');
    }

    /**
     * @psalm-capabilities read-props|io
     */
    private function findForbiddenSetting(Config $config): ?string
    {
        return match (true) {
            $config->level !== $this->config->level => 'a plugin cannot choose the errorLevel',
            !$config->resolve_from_config_file => 'the paths would depend on where Psalm runs',
            !$config->run_taint_analysis => 'Psalm would not look for tainted input',
            !$config->use_docblock_types => 'Psalm would not read the taint annotations',
            !$config->load_library_stubs => 'Psalm would not know the taints of the libraries',
            $config->getMockClasses() !== []
                || $config->getUniversalObjectCrates() !== $this->config->getUniversalObjectCrates()
                    => 'Psalm would not follow tainted input through these classes',
            array_any(
                array_keys($config->globals),
                static fn(string $name): bool => VariableFetchAnalyzer::isSuperGlobal($name)
                    || $name === '$argv'
                    || $name === '$argc',
            ) => 'Psalm would take what the user sends for safe',
            $config->autoloader !== null && !is_file($config->autoloader) => 'the autoloader has to be a file',
            $config->error_baseline !== null => 'a baseline can hide security issues',
            $config->ignore_include_side_effects => 'Psalm would not look for security issues in included files',
            $config->trigger_error_exits === 'always' => 'Psalm would not analyse the code after trigger_error()',
            $config->throw_exception => 'Psalm would stop at the first issue',
            !$config->allow_includes => 'Psalm would stop at the first include',
            !$config->reportsInfo() => 'it hides the security issues that a lenient errorLevel makes info',
            !$config->disable_suppress_all => 'it lets @psalm-suppress all hide security issues',
            $config->hide_external_errors => 'it hides the security issues outside of <projectFiles>',
            $config->hide_all_errors_except_passed_files => 'it hides the security issues of the files that a run on'
                . ' some files includes',
            default => null,
        };
    }

    /**
     * Plugins find security issues too, so none turns off another one
     */
    private function findOtherPlugins(Config $config): ?string
    {
        $classes = self::getPluginClasses($config);
        $expected = self::getPluginClasses($this->config);

        if (array_diff($expected, $classes) !== []
            || ($this->config->load_library_plugins && !$config->load_library_plugins)
        ) {
            return 'a plugin cannot turn off the others';
        }

        foreach (array_diff($classes, $expected) as $class) {
            $config->loadPlugin(null, $class);
        }

        return null;
    }

    /**
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getPluginClasses(Config $config): array
    {
        $classes = [];
        foreach ($config->getPluginClasses() as ['class' => $class]) {
            $classes[] = ltrim($class, '\\');
        }

        return $classes;
    }

    /**
     * @psalm-capabilities read-props
     */
    private function findLoweredSecurityIssue(Config $config): ?string
    {
        foreach ($config->getIssueHandlers() as $type => $handler) {
            if (!$handler->lowersLevel()) {
                continue;
            }

            // Config names the issues of plugins like those of Psalm, and they may be security issues
            $class = 'Psalm\\Issue\\' . $type;
            if (!is_a($class, CodeIssue::class, true)
                || is_a($class, SecurityIssue::class, true)
            ) {
                return $type . ' is a security issue, or not an issue of Psalm: a plugin cannot lower its level';
            }
        }

        return null;
    }

    /**
     * The source is the directory given to `psalm --init`, else src, else the autoload directories of composer.json
     *
     * @param non-empty-string $contents
     */
    private function findLostSource(string $contents, Config $config): ?string
    {
        $paths = [...$config->getProjectDirectories(), ...$config->getProjectFiles()];
        if ($this->source_dir !== null) {
            $directory = $this->resolve($this->source_dir);
            if (array_any($paths, static fn(string $path): bool => !self::contains($directory, $path))) {
                return 'psalm --init ' . $this->source_dir . ' analyses only that directory';
            }
        }

        if (!in_array('php', $config->getFileExtensions(), true)) {
            return 'Psalm would not analyse .php files: add this extension too';
        }

        $ignored = array_diff_key($this->getIgnored($contents), $this->ignored);
        foreach ($this->sources as $i => $source) {
            $place = $i === 0 ? 'the project' : Path::makeRelative($source, $this->current_dir);
            foreach ($ignored as $path => $name) {
                if ($i === 0 ? self::contains(rtrim($path, '*/\\'), $source) : self::mayMatch($path, $source)) {
                    return 'a plugin cannot ignore ' . $name . ', as ' . $place . ' has to be analysed';
                }
            }

            $directory = $source . DIRECTORY_SEPARATOR;
            if (!$config->isInProjectDirs($directory) && $this->config->isInProjectDirs($directory)) {
                return $place . ' has to be analysed';
            }
        }

        return $paths === [] ? 'no path would be analysed' : null;
    }

    /**
     * What Psalm doesn't analyse, or not for taints: what the config ignores, and its cache
     *
     * @return array<string, string> the names by their paths, which are real up to the first name with a wildcard
     */
    private function getIgnored(string $contents): array
    {
        $xml = new SimpleXMLElement($contents);
        $names = isset($xml['cacheDirectory']) ? [(string) $xml['cacheDirectory']] : [];
        foreach ([$xml->projectFiles, $xml->taintAnalysis] as $parent) {
            foreach ($parent->ignoreFiles ?? [] as $ignore_files) {
                foreach ($ignore_files->children() ?? [] as $path) {
                    $names[] = (string) $path['name'];
                }
            }
        }

        $ignored = [];
        foreach ($names as $name) {
            $directory = (string) preg_replace('~[^/\\\\]*\*.*~s', '', $name);
            $pattern = substr($name, strlen($directory));
            $ignored[$this->resolve($directory) . ($pattern === '' ? '' : DIRECTORY_SEPARATOR . $pattern)] = $name;
        }

        return $ignored;
    }

    /**
     * Whether what is ignored can have a part of the source, now or later
     *
     * @psalm-pure
     */
    private static function mayMatch(string $ignored, string $source): bool
    {
        if (!str_contains($ignored, '*')) {
            return self::contains($ignored, $source) || self::contains($source, $ignored);
        }

        $start = strtolower(substr($ignored, 0, (int) strpos($ignored, '*')));
        $source = strtolower($source . DIRECTORY_SEPARATOR);

        return str_starts_with($source, $start) || str_starts_with($start, $source);
    }

    /**
     * The absolute path, without links as far as it exists
     */
    private function resolve(string $path): string
    {
        $path = Path::makeAbsolute($path, $this->current_dir);
        $missing = '';
        while (($real_path = realpath($path)) === false && dirname($path) !== $path) {
            $missing = DIRECTORY_SEPARATOR . basename($path) . $missing;
            $path = dirname($path);
        }

        return rtrim((string) $real_path, DIRECTORY_SEPARATOR) . $missing;
    }

    /**
     * Whether $path is $directory or in it, in any case, as FileFilter compares them
     *
     * @psalm-pure
     */
    private static function contains(string $directory, string $path): bool
    {
        return str_starts_with(
            strtolower(rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR),
            strtolower(rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR),
        );
    }
}
