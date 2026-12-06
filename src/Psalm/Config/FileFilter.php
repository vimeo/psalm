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
use function array_merge;
use function array_shift;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function explode;
use function glob;
use function implode;
use function in_array;
use function is_dir;
use function is_iterable;
use function is_string;
use function max;
use function min;
use function preg_match;
use function preg_replace;
use function preg_split;
use function realpath;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;
use function str_contains;
use function str_replace;
use function stripos;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

use const DIRECTORY_SEPARATOR;
use const E_WARNING;
use const GLOB_NOSORT;
use const GLOB_ONLYDIR;
use const PHP_INT_MAX;

/**
 * @psalm-consistent-constructor
 * @api
 */
class FileFilter
{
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
     * @var array<non-empty-string>
     */
    protected array $method_ids = [];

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

    private int $min_directory_length = PHP_INT_MAX;

    private int $max_directory_length = 0;

    /**
     * @psalm-mutation-free
     */
    public function __construct(protected bool $inclusive)
    {
    }

    /**
     * @return static
     */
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
                $directory_path = (string) ($directory['name'] ?? '');
                $ignore_type_stats = (bool) ($directory['ignoreTypeStats'] ?? false);
                $resolve_symlinks = (bool) ($directory['resolveSymlinks'] ?? false);
                $declare_strict_types = (bool) ($directory['useStrictTypes'] ?? false);

                if (Path::isAbsolute($directory_path)) {
                    /** @var non-empty-string */
                    $prospective_directory_path = $directory_path;
                } else {
                    $prospective_directory_path = $base_dir . DIRECTORY_SEPARATOR . $directory_path;
                }

                if (str_contains($prospective_directory_path, '*')) {
                    // Strip meaningless trailing recursive wildcard like "path/**/" or "path/**"
                    $prospective_directory_path = (string) preg_replace(
                        '#(\/\*\*)+\/?$#',
                        '/',
                        $prospective_directory_path,
                    );
                    // Split by /**/, allow duplicated wildcards like "path/**/**/path" and any leading dir separator.
                    /** @var non-empty-list<non-empty-string> $path_parts */
                    $path_parts = preg_split('#(\/|\\\)(\*\*\/)+#', $prospective_directory_path);
                    $globs = self::recursiveGlob($path_parts, true);

                    if (empty($globs)) {
                        if ($allow_missing_files) {
                            $filter->has_missing_paths = true;

                            continue;
                        }

                        throw new ConfigException(
                            'Could not resolve config path to ' . $base_dir
                            . DIRECTORY_SEPARATOR . $directory_path,
                        );
                    }

                    $directory_paths = [];

                    foreach ($globs as $glob_index => $glob_directory_path) {
                        if (!$glob_directory_path) {
                            if ($allow_missing_files) {
                                $filter->has_missing_paths = true;

                                continue;
                            }

                            throw new ConfigException(
                                'Could not resolve config path to ' . $base_dir
                                . DIRECTORY_SEPARATOR . $directory_path . ':' . $glob_index,
                            );
                        }

                        $directory_paths[] = $glob_directory_path;
                    }
                } else {
                    $directory_path = realpath($prospective_directory_path);

                    if (!$directory_path) {
                        if ($allow_missing_files) {
                            $filter->has_missing_paths = true;

                            continue;
                        }

                        throw new ConfigException(
                            'Could not resolve config path to ' . $prospective_directory_path,
                        );
                    }

                    if (!is_dir($directory_path)) {
                        throw new ConfigException($directory_path . ' is not a directory');
                    }

                    $directory_paths = [$directory_path];
                }

                foreach ($directory_paths as $directory_path) {
                    if ($resolve_symlinks) {
                        /** @var RecursiveDirectoryIterator */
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
                                    $filter->addConfiguredDirectory(
                                        $linked_path,
                                        $ignore_type_stats,
                                        $declare_strict_types,
                                    );
                                }
                            }

                            $iterator->next();
                        }
                    }

                    $filter->addConfiguredDirectory($directory_path, $ignore_type_stats, $declare_strict_types);
                }
            }
        }

        if (isset($config['file']) && is_iterable($config['file'])) {
            /** @var array $file */
            foreach ($config['file'] as $file) {
                $file_path = (string) ($file['name'] ?? '');

                if (Path::isAbsolute($file_path)) {
                    /** @var non-empty-string */
                    $prospective_file_path = $file_path;
                } else {
                    $prospective_file_path = $base_dir . DIRECTORY_SEPARATOR . $file_path;
                }

                if (str_contains($prospective_file_path, '*')) {
                    // Split by /**/, allow duplicated wildcards like "path/**/**/path" and any leading dir separator.
                    /** @var non-empty-list<non-empty-string> $path_parts */
                    $path_parts = preg_split('#(\/|\\\)(\*\*\/)+#', $prospective_file_path);
                    $globs = self::recursiveGlob($path_parts, false);

                    if (empty($globs)) {
                        if ($allow_missing_files) {
                            $filter->has_missing_paths = true;

                            continue;
                        }

                        throw new ConfigException(
                            'Could not resolve config path to ' . $base_dir . DIRECTORY_SEPARATOR .
                            $file_path,
                        );
                    }

                    foreach ($globs as $glob_index => $glob_file_path) {
                        if (!$glob_file_path) {
                            if ($allow_missing_files) {
                                $filter->has_missing_paths = true;

                                continue;
                            }

                            throw new ConfigException(
                                'Could not resolve config path to ' . $base_dir . DIRECTORY_SEPARATOR .
                                $file_path . ':' . $glob_index,
                            );
                        }
                        $filter->addFile($glob_file_path);
                    }
                    continue;
                }

                $file_path = (string) realpath($prospective_file_path);

                if (!$file_path) {
                    if ($allow_missing_files) {
                        $filter->has_missing_paths = true;

                        continue;
                    }

                    throw new ConfigException(
                        'Could not resolve config path to ' . $prospective_file_path,
                    );
                }

                $filter->addFile($file_path);
            }
        }

        if (isset($config['referencedClass']) && is_iterable($config['referencedClass'])) {
            /** @var array $referenced_class */
            foreach ($config['referencedClass'] as $referenced_class) {
                $class_name = strtolower((string) ($referenced_class['name'] ?? ''));

                if (str_contains($class_name, '*')) {
                    $regex = '/' . str_replace('*', '.*', str_replace('\\', '\\\\', $class_name)) . '/i';
                    $filter->fq_classlike_patterns[] = $regex;
                    $filter->fq_classlike_pattern_names[] = $class_name;
                } else {
                    $filter->fq_classlike_names[] = $class_name;
                }
            }
        }

        if (isset($config['referencedMethod']) && is_iterable($config['referencedMethod'])) {
            /** @var array $referenced_method */
            foreach ($config['referencedMethod'] as $referenced_method) {
                $method_id = $referenced_method['name'] ?? '';
                if (!is_string($method_id)
                    || (!preg_match('/^[^:]+::[^:]+$/', $method_id) && !static::isRegularExpression($method_id))) {
                    throw new ConfigException(
                        'Invalid referencedMethod ' . ((string) $method_id),
                    );
                }

                if ($method_id === '') {
                    continue;
                }

                $filter->method_ids[] = strtolower($method_id);
            }
        }

        if (isset($config['referencedFunction']) && is_iterable($config['referencedFunction'])) {
            /** @var array $referenced_function */
            foreach ($config['referencedFunction'] as $referenced_function) {
                $function_id = $referenced_function['name'] ?? '';
                if (!is_string($function_id)
                    || (!preg_match('/^[a-zA-Z_\x80-\xff](?:[\\\\]?[a-zA-Z0-9_\x80-\xff]+)*$/', $function_id)
                        && !preg_match('/^[^:]+::[^:]+$/', $function_id) // methods are also allowed
                        && !static::isRegularExpression($function_id))) {
                    throw new ConfigException(
                        'Invalid referencedFunction ' . ((string) $function_id),
                    );
                }

                if ($function_id === '') {
                    continue;
                }

                $filter->method_ids[] = strtolower($function_id);
            }
        }

        if (isset($config['referencedProperty']) && is_iterable($config['referencedProperty'])) {
            /** @var array $referenced_property */
            foreach ($config['referencedProperty'] as $referenced_property) {
                $filter->property_ids[] = strtolower((string) ($referenced_property['name'] ?? ''));
            }
        }

        if (isset($config['referencedConstant']) && is_iterable($config['referencedConstant'])) {
            /** @var array $referenced_constant */
            foreach ($config['referencedConstant'] as $referenced_constant) {
                $filter->class_constant_ids[] = strtolower((string) ($referenced_constant['name'] ?? ''));
            }
        }

        if (isset($config['referencedVariable']) && is_iterable($config['referencedVariable'])) {
            /** @var array $referenced_variable */
            foreach ($config['referencedVariable'] as $referenced_variable) {
                $filter->var_names[] = strtolower((string) ($referenced_variable['name'] ?? ''));
            }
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
                    'resolveSymlinks' => strtolower((string) ($directory['resolveSymlinks'] ?? '')) === 'true',
                    'useStrictTypes' => strtolower((string) ($directory['useStrictTypes'] ?? '')) === 'true',
                ];
            }
        }

        if ($e->file) {
            $config['file'] = [];
            foreach ($e->file as $file) {
                $config['file'][]['name'] = (string) $file['name'];
            }
        }

        if ($e->referencedClass) {
            $config['referencedClass'] = [];
            foreach ($e->referencedClass as $referenced_class) {
                $config['referencedClass'][]['name'] = strtolower((string)$referenced_class['name']);
            }
        }

        if ($e->referencedMethod) {
            $config['referencedMethod'] = [];
            foreach ($e->referencedMethod as $referenced_method) {
                $config['referencedMethod'][]['name'] = (string)$referenced_method['name'];
            }
        }

        if ($e->referencedFunction) {
            $config['referencedFunction'] = [];
            foreach ($e->referencedFunction as $referenced_function) {
                $config['referencedFunction'][]['name'] = strtolower((string)$referenced_function['name']);
            }
        }

        if ($e->referencedProperty) {
            $config['referencedProperty'] = [];
            foreach ($e->referencedProperty as $referenced_property) {
                $config['referencedProperty'][]['name'] = strtolower((string)$referenced_property['name']);
            }
        }

        if ($e->referencedConstant) {
            $config['referencedConstant'] = [];
            foreach ($e->referencedConstant as $referenced_constant) {
                $config['referencedConstant'][]['name'] = strtolower((string)$referenced_constant['name']);
            }
        }

        if ($e->referencedVariable) {
            $config['referencedVariable'] = [];
            foreach ($e->referencedVariable as $referenced_variable) {
                $config['referencedVariable'][]['name'] = strtolower((string)$referenced_variable['name']);
            }
        }

        return self::loadFromArray($config, $base_dir, $inclusive);
    }

    /**
     * @psalm-assert-if-true non-empty-string $string
     */
    private static function isRegularExpression(string $string): bool
    {
        if ($string === '') {
            return false;
        }

        set_error_handler(
            static fn(): bool => true,
            E_WARNING,
        );
        $is_regexp = preg_match($string, '') !== false;
        restore_error_handler();

        return $is_regexp;
    }

    /**
     * @param non-empty-list<non-empty-string> $parts
     * @param array<string, true> $visited the real directories already searched for the rest of the pattern
     * @return array<string|false>
     */
    private static function recursiveGlob(array $parts, bool $only_dir, array &$visited = []): array
    {
        if (count($parts) < 2) {
            if ($only_dir) {
                $list = glob($parts[0], GLOB_ONLYDIR | GLOB_NOSORT) ?: [];
            } else {
                $list = array_filter(
                    glob($parts[0], GLOB_NOSORT) ?: [],
                    'file_exists',
                );
            }

            return array_map('realpath', $list);
        }

        $first_dir = self::slashify($parts[0]);

        // a directory reached again through a symlink (a cycle) is not searched again
        $real_dir = realpath($first_dir);
        if ($real_dir !== false) {
            $visited_key = $real_dir . "\0" . implode("\0", array_slice($parts, 1));

            if (isset($visited[$visited_key])) {
                return [];
            }

            $visited[$visited_key] = true;
        }

        $paths = glob($first_dir . '*', GLOB_ONLYDIR | GLOB_NOSORT);
        assert($paths !== false);

        // A directory that matches the next part is not searched for the whole pattern: what matches inside it
        // is found below by searching it for the rest of the pattern, or is inside a match. A matching file is
        // not a directory, so a directory may match the last part of a file pattern and still contain matches.
        if ($only_dir || count($parts) > 2) {
            $next = glob($first_dir . $parts[1], GLOB_ONLYDIR | GLOB_NOSORT);
            assert($next !== false);
            $paths = array_diff($paths, $next);
        }

        $result = [];
        foreach ($paths as $path) {
            $parts[0] = $path;
            $result = array_merge($result, self::recursiveGlob($parts, $only_dir, $visited));
        }
        array_shift($parts);
        $parts[0] =  $first_dir . $parts[0];

        return array_merge($result, self::recursiveGlob($parts, $only_dir, $visited));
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
            $listed = isset($this->file_set[$file_name])
                || self::isInDirectories(
                    $file_name,
                    $this->directory_set,
                    $this->min_directory_length,
                    $this->max_directory_length,
                    false,
                );
        } else {
            $listed = ($this->file_set_lowercase && isset($this->file_set_lowercase[strtolower($file_name)]))
                || self::isInDirectories(
                    $file_name,
                    $this->directory_set_lowercase,
                    $this->min_directory_length,
                    $this->max_directory_length,
                    true,
                );
        }

        return $listed === $this->inclusive;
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
        bool $lowercase,
    ): bool {
        if (!$directories) {
            return false;
        }

        $last_offset = min($max_length, strlen($file_name)) - 1;
        $offset = $min_length - 1;

        while ($offset <= $last_offset) {
            $offset = strpos($file_name, DIRECTORY_SEPARATOR, $offset);

            if ($offset === false || $offset > $last_offset) {
                return false;
            }

            $prefix = substr($file_name, 0, ++$offset);

            if (isset($directories[$lowercase ? strtolower($prefix) : $prefix])) {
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
        if ($this->fq_classlike_patterns) {
            foreach ($this->fq_classlike_patterns as $pattern) {
                if (preg_match($pattern, $fq_classlike_name)) {
                    return true;
                }
            }
        }

        return in_array(strtolower($fq_classlike_name), $this->fq_classlike_names, true);
    }

    /**
     * @psalm-mutation-free
     */
    public function allowsMethod(string $method_id): bool
    {
        if (!$this->method_ids) {
            return false;
        }

        if (preg_match('/^[^:]+::[^:]+$/', $method_id)) {
            $method_stub = '*::' . explode('::', $method_id)[1];

            foreach ($this->method_ids as $config_method_id) {
                if ($config_method_id === $method_id) {
                    return true;
                }

                if ($config_method_id === $method_stub) {
                    return true;
                }

                if ($config_method_id[0] === '/' && preg_match($config_method_id, $method_id)) {
                    return true;
                }
            }

            return false;
        }

        return in_array($method_id, $this->method_ids, true);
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
     * methods, properties, class constants and variables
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

        if ($this instanceof ProjectFileFilter) {
            if ($ignore_type_stats) {
                $this->ignore_type_stats[$dir_name] = true;
            }

            if ($declare_strict_types) {
                $this->declare_strict_types[$dir_name] = true;
            }
        }

        $this->addDirectory($dir_name);
    }
}
