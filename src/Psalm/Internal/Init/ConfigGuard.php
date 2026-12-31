<?php

declare(strict_types=1);

namespace Psalm\Internal\Init;

use DOMDocument;
use Psalm\Config;
use Psalm\Exception\ConfigException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Composer;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\SecurityIssue;
use SimpleXMLElement;
use Symfony\Component\Filesystem\Path;

use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function dirname;
use function dom_import_simplexml;
use function file_get_contents;
use function in_array;
use function is_a;
use function is_dir;
use function is_file;
use function json_decode;
use function libxml_clear_errors;
use function libxml_get_errors;
use function libxml_use_internal_errors;
use function preg_replace;
use function realpath;
use function rtrim;
use function str_starts_with;
use function strstr;
use function strtolower;
use function strval;

use const DIRECTORY_SEPARATOR;

/**
 * What a plugin can't do to the config `psalm --init` creates
 *
 * @internal
 */
final class ConfigGuard
{
    /** `<plugins><pluginClass class="Acme\Plugin" /></plugins>` */
    private const PLUGINS = '/p:psalm/p:plugins/p:pluginClass/@class';

    /** `<projectFiles><directory name="src" /></projectFiles>` */
    private const SOURCES = '/p:psalm/p:projectFiles/*/@name';

    /**
     * `<projectFiles><ignoreFiles><directory name="tests" /></ignoreFiles></projectFiles>`, the same in
     * `<taintAnalysis>`, and `<psalm cacheDirectory="cache">`, as Psalm doesn't analyse its cache
     */
    private const IGNORED = '/p:psalm/p:projectFiles/p:ignoreFiles/*/@name'
        . ' | /p:psalm/p:taintAnalysis/p:ignoreFiles/*/@name'
        . ' | /p:psalm/@cacheDirectory';

    /** `<issueHandlers><TaintedHtml errorLevel="info" /></issueHandlers>` */
    private const HANDLERS = '/p:psalm/p:issueHandlers/*';

    /** In a handler: `<TaintedHtml errorLevel="info" />` or `<TaintedHtml><errorLevel type="info">` */
    private const LOWERED = 'descendant-or-self::*[@errorLevel!="error" or @type!="error"]';

    private readonly string $dir;

    /** @var list<string> the absolute paths of the declared source, or of the project if Psalm guessed the source */
    private readonly array $sources;

    /**
     * @param Config $config the config without the changes of the plugins
     * @param non-empty-string $contents
     * @param ?string $source_dir the directory given to `psalm --init`
     */
    public function __construct(
        private readonly Config $config,
        string $contents,
        private readonly ?string $source_dir,
    ) {
        $dir = $this->dir = Path::canonicalize($config->base_dir);
        $is_guessed = false;
        if ($source_dir === null && !is_dir($dir . '/src')) {
            /** @var array{autoload?: array{psr-4?: array<string, mixed>, psr-0?: array<string, mixed>}}|null $composer_json */
            $composer_json = json_decode((string) @file_get_contents(Composer::getJsonFilePath($dir)), true);
            $autoload = [...$composer_json['autoload']['psr-4'] ?? [], ...$composer_json['autoload']['psr-0'] ?? []];
            $is_guessed = $autoload === [] || in_array('', $autoload, true);
        }
        $this->sources = $is_guessed ? [$dir] : $this->getPaths(self::SOURCES, $contents);
    }

    /**
     * The directory given to `psalm --init` wins over what a plugin adds, which can't know it
     */
    public function removeOtherPaths(SimpleXMLElement $psalmXml): void
    {
        $source_dir = Path::makeAbsolute($this->source_dir ?? '/', $this->dir);
        foreach (self::query($psalmXml, self::SOURCES . '/..') as $path) {
            if ($this->source_dir !== null
                && !Path::isBasePath($source_dir, Path::makeAbsolute((string) $path['name'], $this->dir))
            ) {
                $node = dom_import_simplexml($path);
                $node->parentNode?->removeChild($node);
            }
        }
    }

    /**
     * @param non-empty-string $before the contents without the changes of the plugin
     * @param non-empty-string $after
     * @throws ConfigException if the plugin can't change this
     */
    public function check(string $before, string $after): void
    {
        self::checkNames($after);

        $config = Config::loadFromXML($this->config->base_dir, $after);
        $version = $config->getPhpVersionFromConfig();
        if ($version !== null) {
            ProjectAnalyzer::checkPhpVersion($version);
        }

        $problem = $this->findForbiddenSetting($config)
            ?? $this->findLostSource($config, $before, $after)
            ?? self::findLoweredIssue($after)
            ?? self::findRepeatedSection($after);
        $removed_plugins = array_diff(self::find(self::PLUGINS, $before), self::find(self::PLUGINS, $after));
        if ($removed_plugins !== []) {
            $problem ??= 'it cannot remove another plugin';
        }
        if ($problem !== null) {
            throw new ConfigException($problem);
        }
    }

    /**
     * config.xsd accepts the attributes it doesn't know, for the configs of other versions of Psalm
     *
     * @param non-empty-string $contents
     * @throws ConfigException
     */
    private static function checkNames(string $contents): void
    {
        $schema = (string) file_get_contents(dirname(__DIR__, 4) . '/config.xsd');
        $use_internal_errors = libxml_use_internal_errors(true);
        $document = new DOMDocument();
        $document->loadXML($contents);
        $is_valid = $document->schemaValidateSource((string) preg_replace('~<xs:anyAttribute [^>]*/>~', '', $schema));
        $message = libxml_get_errors()[0]->message ?? '';
        libxml_clear_errors();
        libxml_use_internal_errors($use_internal_errors);
        if (!$is_valid) {
            throw new ConfigException((string) preg_replace('/\{[^}]*\}/', '', $message));
        }
    }

    /**
     * @psalm-capabilities read-props|io
     */
    private function findForbiddenSetting(Config $config): ?string
    {
        return match (true) {
            $config->level !== $this->config->level => 'it cannot choose the errorLevel',
            !$config->resolve_from_config_file => 'the paths would depend on where Psalm runs',
            !$config->load_library_plugins => 'it cannot turn off the other plugins',
            !in_array('php', $config->getFileExtensions(), true) => 'Psalm would not analyse .php files',
            $config->autoloader !== null && !is_file($config->autoloader) => 'the autoloader has to be a file',
            !$config->run_taint_analysis => 'Psalm would not look for tainted input',
            !$config->use_docblock_types => 'Psalm would not read the taint annotations',
            !$config->load_library_stubs => 'Psalm would not know the taints of the libraries',
            $config->getMockClasses() !== [] => 'Psalm would not follow tainted input through <mockClasses>',
            $config->getUniversalObjectCrates() !== $this->config->getUniversalObjectCrates()
                => 'Psalm would not follow tainted input through <universalObjectCrates>',
            array_filter(array_keys($config->globals), VariableFetchAnalyzer::isSuperGlobal(...)) !== []
                || isset($config->globals['$argv']) => 'Psalm would take what the user sends for safe',
            $config->error_baseline !== null => 'a baseline can hide security issues',
            $config->ignore_include_side_effects => 'Psalm would not look for security issues in included files',
            $config->trigger_error_exits === 'always' => 'Psalm would not analyse the code after trigger_error()',
            !$config->allow_includes => 'Psalm would stop at the first include',
            $config->throw_exception => 'Psalm would stop at the first issue',
            !$config->report_info => 'it hides the security issues that a lenient errorLevel makes info',
            !$config->disable_suppress_all => 'it lets @psalm-suppress all hide security issues',
            $config->hide_external_errors => 'it hides the security issues outside of <projectFiles>',
            $config->hide_all_errors_except_passed_files => 'it hides the security issues of included files',
            default => null,
        };
    }

    /**
     * The source is the directory given to `psalm --init`, else src, else the autoload directories of composer.json
     */
    private function findLostSource(Config $config, string $before, string $after): ?string
    {
        if ($this->getPaths(self::SOURCES, $after) === [] && $this->getPaths(self::SOURCES, $before) !== []) {
            return '<projectFiles> has no path';
        }

        $ignored = array_diff($this->getPaths(self::IGNORED, $after), $this->getPaths(self::IGNORED, $before));
        foreach ($this->sources as $source) {
            foreach ($ignored as $path) {
                if ($this->canHide($path, $source)) {
                    return 'it cannot ignore ' . $path . ', as ' . $source . ' has to be analysed';
                }
            }

            $directory = (string) realpath($source) . DIRECTORY_SEPARATOR;
            if ($this->config->isInProjectDirs($directory) && !$config->isInProjectDirs($directory)) {
                return 'it cannot remove ' . $source;
            }
        }

        return null;
    }

    /**
     * Whether what is ignored can have a part of the source, now or later. Directories in the project directory can be
     * ignored.
     *
     * @psalm-capabilities read-props
     */
    private function canHide(string $ignored, string $source): bool
    {
        $ignored = strtolower($ignored) . '/';
        if ($source === $this->dir) {
            return str_starts_with(strtolower($source) . '/', rtrim($ignored, '*/') . '/');
        }

        $start = (string) strstr($ignored . '*', '*', true);
        $source = strtolower($source) . '/';

        return str_starts_with($source, $start) || str_starts_with($start, $source);
    }

    private static function findLoweredIssue(string $contents): ?string
    {
        foreach (self::query(new SimpleXMLElement($contents), self::HANDLERS) as $handler) {
            $type = $handler->getName() === 'PluginIssue' ? (string) $handler['name'] : $handler->getName();
            $class = 'Psalm\\Issue\\' . $type;
            if ((!is_a($class, CodeIssue::class, true) || is_a($class, SecurityIssue::class, true))
                && ($handler->xpath(self::LOWERED) ?? []) !== []
            ) {
                return 'it cannot lower the level of ' . $type . ', which is or may be a security issue';
            }
        }

        return null;
    }

    /**
     * config.xsd can't refuse it
     */
    private static function findRepeatedSection(string $contents): ?string
    {
        $psalmXml = new SimpleXMLElement($contents);
        $names = array_map(
            static fn(SimpleXMLElement $node): string => $node->getName(),
            self::query($psalmXml, '/p:psalm/*'),
        );
        $ignored = self::query($psalmXml, '/p:psalm/*/p:ignoreFiles[2]');

        return $names === array_unique($names) && $ignored === []
            ? null
            : 'a section or <ignoreFiles> is there twice, and Psalm reads only the first one';
    }

    /**
     * @return list<string> absolute, with "/", and with their wildcards
     */
    private function getPaths(string $xpath, string $contents): array
    {
        return array_map(
            fn(string $path): string => Path::makeAbsolute($path, $this->dir),
            self::find($xpath, $contents),
        );
    }

    /**
     * @return list<string>
     */
    private static function find(string $xpath, string $contents): array
    {
        return array_map(strval(...), self::query(new SimpleXMLElement($contents), $xpath));
    }

    /**
     * @param string $xpath with the prefix "p" for the elements of the config: XPath has no default namespace
     * @return list<SimpleXMLElement>
     */
    private static function query(SimpleXMLElement $psalmXml, string $xpath): array
    {
        $psalmXml->registerXPathNamespace('p', Config::CONFIG_NAMESPACE);

        return array_values($psalmXml->xpath($xpath) ?: []);
    }
}
