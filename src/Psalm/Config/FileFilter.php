<?php

declare(strict_types=1);

namespace Psalm\Config;

use FilesystemIterator;
use Psalm\Exception\ConfigException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SimpleXMLElement;
use Symfony\Component\Filesystem\Path;

use function array_diff;
use function array_filter;
use function array_map;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function file_exists;
use function glob;
use function implode;
use function in_array;
use function is_dir;
use function is_iterable;
use function ltrim;
use function max;
use function min;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_split;
use function realpath;
use function rtrim;
use function str_contains;
use function str_replace;
use function stripos;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

use const DIRECTORY_SEPARATOR;
use const GLOB_NOSORT;
use const GLOB_ONLYDIR;
use const PHP_INT_MAX;

/**
 * @psalm-consistent-constructor
 * @api
 */
class FileFilter
{
    /** The elements of the config that only have a `name` */
    private const NAMED_ELEMENTS = [
        'file',
        'referencedClass',
        'referencedMethod',
        'referencedFunction',
        'referencedProperty',
        'referencedConstant',
        'referencedVariable',
    ];

    /** What can't start a name is the delimiter of a regular expression */
    private const METHOD_ID_PATTERN = '/^[\w*\x80-\xff][^:]*::[^:]+$/';

    private const FUNCTION_ID_PATTERN = '/^[a-zA-Z_\x80-\xff](?:[\\\\]?[a-zA-Z0-9_\x80-\xff]+)*$/';

    /**
     * Add to it with addDirectory(): allows() reads an index that method maintains
     *
     * @var array<string>
     */
    protected array $directories = [];

    /**
     * Add to it with addFile(): allows() reads an index that method maintains
     *
     * @var array<string>
     */
    protected array $files = [];

    /**
     * @var array<string>
     */
    protected array $fq_classlike_names = [];

    /**
     * @var array<non-empty-string>
     */
    protected array $fq_classlike_patterns = [];

    /**
     * The wildcard class names of $fq_classlike_patterns, lowercased
     *
     * @var array<string>
     */
    protected array $fq_classlike_pattern_names = [];

    /**
     * @var array<string>
     */
    protected array $method_ids = [];

    /**
     * The regular expressions that select methods and functions, as written in the config
     *
     * @var list<string>
     */
    private array $method_patterns = [];

    /**
     * @var array<string>
     */
    protected array $property_ids = [];

    /**
     * @var array<string>
     */
    protected array $class_constant_ids = [];

    /**
     * @var array<string>
     */
    protected array $var_names = [];

    /**
     * @var array<string>
     */
    protected array $files_lowercase = [];

    /**
     * @var array<string, bool>
     */
    protected array $ignore_type_stats = [];

    /**
     * @var array<string, bool>
     */
    protected array $declare_strict_types = [];

    /**
     * Whether allowMissingFiles dropped a path that doesn't exist
     */
    protected bool $has_missing_paths = false;

    /**
     * @var array<string, true>
     */
    private array $file_set = [];

    /**
     * @var array<string, true>
     */
    private array $file_set_lowercase = [];

    /**
     * @var array<string, true>
     */
    private array $directory_set = [];

    /**
     * @var array<string, true>
     */
    private array $directory_set_lowercase = [];

    /**
     * The file of the last case-insensitive allows(): the issues of a file ask about it one after the other
     */
    private ?string $last_file = null;

    private bool $last_file_listed = false;

    private int $min_directory_length = PHP_INT_MAX;

    private int $max_directory_length = 0;

    /**
     * @psalm-mutation-free
     */
    public function __construct(protected bool $inclusive)
    {
    }

    public static function loadFromArray(
        array $config,
        string $base_dir,
        bool $inclusive,
    ): static {
        $allow_missing_files = ($config['allowMissingFiles'] ?? false) === true;

        $filter = new static($inclusive);

        if (isset($config['directory']) && is_iterable($config['directory'])) {
            /** @var array $directory */
            foreach ($config['directory'] as $directory) {
                $filter->addDirectoriesFromConfig($directory, $base_dir, $allow_missing_files);
            }
        }

        if (isset($config['file']) && is_iterable($config['file'])) {
            /** @var array $file */
            foreach ($config['file'] as $file) {
                $file_path = (string) ($file['name'] ?? '');

                foreach ($filter->resolvePaths($file_path, $base_dir, false, $allow_missing_files) as $resolved_path) {
                    $filter->addFile($resolved_path);
                }
            }
        }

        foreach (self::getNames($config, 'referencedClass') as $class_name) {
            $class_name = strtolower($class_name);

            if (str_contains($class_name, '*')) {
                $filter->fq_classlike_patterns[]
                    = '/^' . str_replace('\*', '.*', preg_quote($class_name, '/')) . '$/i';
                $filter->fq_classlike_pattern_names[] = $class_name;
            } else {
                $filter->fq_classlike_names[] = $class_name;
            }
        }

        foreach (self::getNames($config, 'referencedMethod') as $method_id) {
            $filter->addMethodSelector($method_id, 'referencedMethod', false);
        }

        foreach (self::getNames($config, 'referencedFunction') as $function_id) {
            $filter->addMethodSelector($function_id, 'referencedFunction', true);
        }

        foreach (self::getNames($config, 'referencedProperty') as $property_id) {
            $filter->property_ids[] = strtolower($property_id);
        }

        foreach (self::getNames($config, 'referencedConstant') as $constant_id) {
            $filter->class_constant_ids[] = strtolower($constant_id);
        }

        foreach (self::getNames($config, 'referencedVariable') as $var_name) {
            $filter->var_names[] = strtolower($var_name);
        }

        return $filter;
    }

    public static function loadFromXMLElement(
        SimpleXMLElement $e,
        string $base_dir,
        bool $inclusive,
    ): static {
        $config = [];
        $config['allowMissingFiles'] = ((string) $e['allowMissingFiles']) === 'true';

        if ($e->directory) {
            $config['directory'] = [];
            foreach ($e->directory as $directory) {
                $config['directory'][] = [
                    'name' => (string) $directory['name'],
                    'ignoreTypeStats' => strtolower((string) ($directory['ignoreTypeStats'] ?? '')) === 'true',
                    // the only xs:boolean of these attributes in config.xsd
                    'resolveSymlinks' => in_array(
                        strtolower((string) ($directory['resolveSymlinks'] ?? '')),
                        ['true', '1'],
                        true,
                    ),
                    'useStrictTypes' => strtolower((string) ($directory['useStrictTypes'] ?? '')) === 'true',
                ];
            }
        }

        foreach (self::NAMED_ELEMENTS as $element_name) {
            foreach ($e->{$element_name} ?? [] as $element) {
                $config[$element_name][] = ['name' => (string) $element['name']];
            }
        }

        return self::loadFromArray($config, $base_dir, $inclusive);
    }

    private function addDirectoriesFromConfig(array $directory, string $base_dir, bool $allow_missing_files): void
    {
        $name = (string) ($directory['name'] ?? '');
        $ignore_type_stats = (bool) ($directory['ignoreTypeStats'] ?? false);
        $resolve_symlinks = (bool) ($directory['resolveSymlinks'] ?? false);
        $declare_strict_types = (bool) ($directory['useStrictTypes'] ?? false);

        foreach ($this->resolvePaths($name, $base_dir, true, $allow_missing_files) as $directory_path) {
            if (!is_dir($directory_path)) {
                throw new ConfigException($directory_path . ' is not a directory');
            }

            if ($resolve_symlinks) {
                foreach (self::getLinkedDirectories($directory_path) as $linked_path) {
                    $this->addConfiguredDirectory($linked_path, $ignore_type_stats, $declare_strict_types);
                }
            }

            $this->addConfiguredDirectory($directory_path, $ignore_type_stats, $declare_strict_types);
        }
    }

    /**
     * The directories outside of $directory_path that a symlink inside it leads to
     *
     * @return list<string>
     */
    private static function getLinkedDirectories(string $directory_path): array
    {
        $linked_paths = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory_path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        $iterator->rewind();

        while ($iterator->valid()) {
            if ($iterator->isLink()) {
                $linked_path = realpath($iterator->getPathname());

                if ($linked_path !== false
                    && stripos(self::slashify($linked_path), self::slashify($directory_path)) !== 0
                    && is_dir($linked_path)
                ) {
                    $linked_paths[] = $linked_path;
                }
            }

            $iterator->next();
        }

        return $linked_paths;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addMethodSelector(string $name, string $element_name, bool $allow_functions): void
    {
        if (preg_match(self::METHOD_ID_PATTERN, $name)
            || ($allow_functions && preg_match(self::FUNCTION_ID_PATTERN, $name))
        ) {
            $this->method_ids[] = strtolower($name);
        } elseif (self::isRegularExpression($name)) {
            $this->method_patterns[] = $name;
        } else {
            throw new ConfigException('Invalid ' . $element_name . ' ' . $name);
        }
    }

    /**
     * The names without the leading backslash of a fully qualified one, which no regular expression can start with
     *
     * @return list<string>
     */
    private static function getNames(array $config, string $element_name): array
    {
        $names = [];

        if (isset($config[$element_name]) && is_iterable($config[$element_name])) {
            /** @var array $element */
            foreach ($config[$element_name] as $element) {
                $names[] = ltrim((string) ($element['name'] ?? ''), '\\');
            }
        }

        return $names;
    }

    /**
     * The existing paths a `name` of the config gives, wildcards expanded
     *
     * @return array<non-empty-string>
     */
    private function resolvePaths(string $name, string $base_dir, bool $only_dir, bool $allow_missing_files): array
    {
        $is_absolute = Path::isAbsolute($name);
        $path = $is_absolute ? $name : $base_dir . DIRECTORY_SEPARATOR . $name;

        if (str_contains($name, '*')) {
            $pattern = $is_absolute ? $name : self::escapeGlob($base_dir) . DIRECTORY_SEPARATOR . $name;

            if ($only_dir) {
                // Strip meaningless trailing recursive wildcard like "path/**/" or "path/**"
                $pattern = (string) preg_replace('#([/\\\\]\*\*)+[/\\\\]?$#', '/', $pattern);
            }

            // Split by /**/, allow duplicated wildcards like "path/**/**/path" and any leading dir separator.
            /** @var non-empty-list<non-empty-string> $path_parts */
            $path_parts = preg_split('#[/\\\\](\*\*[/\\\\])+#', $pattern);
            $resolved_paths = self::recursiveGlob($path_parts, $only_dir);
        } else {
            $resolved_paths = [realpath($path)];
        }

        $existing_paths = array_filter($resolved_paths);

        if ($existing_paths === [] || count($existing_paths) < count($resolved_paths)) {
            if (!$allow_missing_files) {
                throw new ConfigException('Could not resolve config path to ' . $path);
            }

            $this->has_missing_paths = true;
        }

        return $existing_paths;
    }

    /**
     * @psalm-pure
     */
    private static function isRegularExpression(string $string): bool
    {
        // "_foo_" and "*foo*" are valid regular expressions, but meant as names
        if ($string === '' || preg_match('/^[\w*\x80-\xff]/', $string)) {
            return false;
        }

        return @preg_match($string, '') !== false;
    }

    /**
     * @param non-empty-list<string> $parts the parts of a pattern around each recursive wildcard
     * @return list<string|false>
     */
    private static function recursiveGlob(array $parts, bool $only_dir): array
    {
        if (count($parts) === 1) {
            return array_map(realpath(...), self::globPaths($parts[0], $only_dir));
        }

        $first_part = array_shift($parts);
        $visited = [];
        $result = [];

        foreach (self::globPaths(self::slashify($first_part), true) as $directory) {
            $result = [...$result, ...self::globBelow($directory, $parts, $only_dir, $visited)];
        }

        return $result;
    }

    /**
     * What matches the parts of a pattern at any depth of a directory
     *
     * @param non-empty-list<string> $parts
     * @param array<string, true> $visited the real directories already searched for the rest of the pattern
     * @return list<string|false>
     */
    private static function globBelow(string $directory, array $parts, bool $only_dir, array &$visited): array
    {
        // a directory reached again through a symlink (a cycle) is not searched again
        $real_directory = realpath($directory);
        $visited_key = ($real_directory === false ? $directory : $real_directory) . "\0" . implode("\0", $parts);

        if (isset($visited[$visited_key])) {
            return [];
        }

        $visited[$visited_key] = true;

        $prefix = self::slashify(self::escapeGlob($directory));
        $next_parts = array_slice($parts, 1);
        $match_only_dir = $only_dir || $next_parts !== [];

        $matches = self::globPaths($prefix . $parts[0], $match_only_dir);
        $subdirectories = self::globPaths($prefix . '*', true);

        // A directory that matches the next part is not searched for the whole pattern: what matches inside it
        // is found below by searching it for the rest of the pattern, or is inside a match. A matching file is
        // not a directory, so a directory may match the last part of a file pattern and still contain matches.
        if ($match_only_dir) {
            $subdirectories = array_diff($subdirectories, $matches);
        }

        $result = [];

        foreach ($subdirectories as $subdirectory) {
            $result = [...$result, ...self::globBelow($subdirectory, $parts, $only_dir, $visited)];
        }

        if ($next_parts === []) {
            return [...$result, ...array_map(realpath(...), $matches)];
        }

        foreach ($matches as $match) {
            $result = [...$result, ...self::globBelow($match, $next_parts, $only_dir, $visited)];
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private static function globPaths(string $pattern, bool $only_dir): array
    {
        $paths = glob($pattern, $only_dir ? GLOB_ONLYDIR | GLOB_NOSORT : GLOB_NOSORT);

        if ($paths === false) {
            return [];
        }

        return $only_dir ? $paths : array_values(array_filter($paths, file_exists(...)));
    }

    /**
     * The glob() pattern that only matches this path
     *
     * @psalm-pure
     */
    private static function escapeGlob(string $path): string
    {
        if (DIRECTORY_SEPARATOR === '/') {
            $path = str_replace('\\', '\\\\', $path);
        }

        return (string) preg_replace('/[*?[]/', '[$0]', $path);
    }

    /**
     * @psalm-pure
     */
    protected static function slashify(string $str): string
    {
        return rtrim($str, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    /**
     * @psalm-mutation-free
     */
    public function allows(string $file_name, bool $case_sensitive = false): bool
    {
        if (!$this->file_set && !$this->directory_set) {
            return !$this->inclusive;
        }

        if ($case_sensitive) {
            return $this->lists($file_name, $this->file_set, $this->directory_set) === $this->inclusive;
        }

        if ($file_name !== $this->last_file) {
            /** @psalm-suppress ImpurePropertyAssignment Cache */
            $this->last_file_listed = $this->lists(
                strtolower($file_name),
                $this->file_set_lowercase,
                $this->directory_set_lowercase,
            );
            /** @psalm-suppress ImpurePropertyAssignment Cache */
            $this->last_file = $file_name;
        }

        return $this->last_file_listed === $this->inclusive;
    }

    /**
     * @param array<string, true> $files
     * @param array<string, true> $directories
     * @psalm-mutation-free
     */
    private function lists(string $file_name, array $files, array $directories): bool
    {
        return isset($files[$file_name]) || self::isInDirectories(
            $file_name,
            $directories,
            $this->min_directory_length,
            $this->max_directory_length,
        );
    }

    /**
     * Directories end with a separator, so only the prefixes of the path that end with one, and are as long as
     * some directory, can match.
     *
     * @param array<string, true> $directories
     * @psalm-pure
     */
    private static function isInDirectories(
        string $file_name,
        array $directories,
        int $min_length,
        int $max_length,
    ): bool {
        if ($directories === []) {
            return false;
        }

        $last_offset = min($max_length, strlen($file_name)) - 1;
        $offset = $min_length - 1;

        while ($offset <= $last_offset) {
            $offset = strpos($file_name, DIRECTORY_SEPARATOR, $offset);

            if ($offset === false || $offset > $last_offset) {
                return false;
            }

            if (isset($directories[substr($file_name, 0, ++$offset)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function allowsClass(string $fq_classlike_name): bool
    {
        foreach ($this->fq_classlike_patterns as $pattern) {
            if (preg_match($pattern, $fq_classlike_name)) {
                return true;
            }
        }

        return in_array(strtolower($fq_classlike_name), $this->fq_classlike_names, true);
    }

    /**
     * @psalm-mutation-free
     */
    public function allowsMethod(string $method_id): bool
    {
        if (in_array($method_id, $this->method_ids, true)) {
            return true;
        }

        if ($this->method_ids
            && preg_match('/^[^:]+::([^:]+)$/', $method_id, $matches)
            && in_array('*::' . $matches[1], $this->method_ids, true)
        ) {
            return true;
        }

        foreach ($this->method_patterns as $pattern) {
            // names are case-insensitive
            if (preg_match($pattern . 'i', $method_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function allowsProperty(string $property_id): bool
    {
        return in_array(strtolower($property_id), $this->property_ids, true);
    }

    /**
     * @psalm-mutation-free
     */
    public function allowsClassConstant(string $constant_id): bool
    {
        return in_array(strtolower($constant_id), $this->class_constant_ids, true);
    }

    /**
     * @psalm-mutation-free
     */
    public function allowsVariable(string $var_name): bool
    {
        return in_array(strtolower($var_name), $this->var_names, true);
    }

    /**
     * @return array<string>
     */
    public function getDirectories(): array
    {
        return $this->directories;
    }

    /**
     * @return array<string>
     */
    public function getFiles(): array
    {
        return $this->files;
    }

    /**
     * What the filter selects by: the resolved files and directories, and the lowercased names of the classes,
     * methods, properties, class constants and variables (a regular expression is given as written)
     *
     * @return array<string>
     * @psalm-mutation-free
     */
    public function getSelectors(): array
    {
        return array_values(array_filter(
            [
                ...$this->files,
                ...$this->directories,
                ...$this->fq_classlike_names,
                ...$this->fq_classlike_pattern_names,
                ...$this->method_ids,
                ...$this->method_patterns,
                ...$this->property_ids,
                ...$this->class_constant_ids,
                ...$this->var_names,
            ],
            static fn(string $selector): bool => $selector !== '',
        ));
    }

    /**
     * @psalm-mutation-free
     */
    public function hasMissingPaths(): bool
    {
        return $this->has_missing_paths;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addFile(string $file_name): void
    {
        $this->files[] = $file_name;
        $this->files_lowercase[] = strtolower($file_name);
        $this->file_set[$file_name] = true;
        $this->file_set_lowercase[strtolower($file_name)] = true;
        $this->last_file = null;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addDirectory(string $dir_name): void
    {
        $dir_name = self::slashify($dir_name);
        $this->directories[] = $dir_name;
        $this->directory_set[$dir_name] = true;
        $this->directory_set_lowercase[strtolower($dir_name)] = true;
        $this->min_directory_length = min($this->min_directory_length, strlen($dir_name));
        $this->max_directory_length = max($this->max_directory_length, strlen($dir_name));
        $this->last_file = null;
    }

    /**
     * @psalm-external-mutation-free
     */
    private function addConfiguredDirectory(
        string $dir_name,
        bool $ignore_type_stats,
        bool $declare_strict_types,
    ): void {
        $dir_name = self::slashify($dir_name);

        if ($ignore_type_stats) {
            $this->ignore_type_stats[$dir_name] = true;
        }

        if ($declare_strict_types) {
            $this->declare_strict_types[$dir_name] = true;
        }

        $this->addDirectory($dir_name);
    }
}
