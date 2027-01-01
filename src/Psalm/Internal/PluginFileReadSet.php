<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Internal\Mcp\FileStates;
use Psalm\Plugin\PluginFileReads;
use Symfony\Component\Filesystem\Path;

use function array_reverse;
use function array_shift;
use function array_unique;
use function array_values;
use function clearstatcache;
use function explode;
use function in_array;
use function is_dir;
use function is_file;
use function is_link;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function realpath;
use function rtrim;
use function scandir;
use function serialize;
use function sort;
use function str_contains;
use function str_replace;
use function strcasecmp;
use function strrchr;
use function strtr;

/**
 * What the enabled plugins say they read (see PluginFileReadsInterface). Nothing else interprets a declaration: the
 * keys of the caches, the overlays Psalm refuses and the plugins an answer lists with unknown reads come from here.
 *
 * @internal
 */
final class PluginFileReadSet
{
    /**
     * For each declaration, what its paths name: see compile()
     *
     * @var array<int, list<array{string, non-empty-string, non-empty-string}>>
     */
    private array $patterns = [];

    /** @var array<int, array<string, string>>|null for each declaration, the files that exist => their real paths */
    private ?array $files = null;

    /** @var list<string>|null */
    private ?array $cache_dependencies = null;

    /**
     * @param list<array{string, ?PluginFileReads}> $declarations the name of each plugin and what it declares. Two can
     *     have the same name.
     */
    public function __construct(
        private readonly string $base_dir,
        private readonly array $declarations,
        private readonly FileStates $file_states = new FileStates(),
    ) {
        $root = realpath($base_dir);
        foreach ($declarations as $i => [, $reads]) {
            foreach ($reads->paths ?? [] as $file) {
                // marks the wildcards, as the project directory can have the same characters in its name
                $file = strtr($file, '*?', "\1\2");
                $this->patterns[$i][] = self::compile(Path::makeAbsolute($file, $root === false ? $base_dir : $root));
            }
        }
    }

    /**
     * The plugins that may read more than they say
     *
     * @return list<string>
     * @psalm-capabilities read-props
     */
    public function getPluginsWithUnknownReads(): array
    {
        $plugins = [];
        foreach ($this->declarations as [$plugin, $reads]) {
            if (!$reads?->exhaustive) {
                $plugins[] = $plugin;
            }
        }
        sort($plugins);

        return array_values(array_unique($plugins));
    }

    /**
     * The plugin that reads the file, which does not have to exist
     *
     * @param string $path absolute, without links
     */
    public function getOwner(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);

        foreach ($this->patterns as $i => $patterns) {
            foreach ($patterns as [, , $expression]) {
                if (preg_match($expression, $path) === 1) {
                    return $this->declarations[$i][0];
                }
            }
        }

        // A plugin may name the file through a link. The case is ignored here and in the expressions, as the file
        // system may ignore it: an overlay refused or a file in the key too many is safe, one too few is not.
        foreach ($this->getFiles() as $i => $files) {
            foreach ($files as $real_path) {
                if (strcasecmp($real_path, $path) === 0) {
                    return $this->declarations[$i][0];
                }
            }
        }

        return null;
    }

    /**
     * What the caches are keyed on: each declaration, and the contents of the files it matches
     *
     * @return list<string>
     */
    public function getCacheDependencies(): array
    {
        if ($this->cache_dependencies !== null) {
            return $this->cache_dependencies;
        }

        $dependencies = [];
        foreach ($this->declarations as $i => [$plugin, $reads]) {
            if ($reads === null) {
                continue;
            }

            $dependencies[] = serialize([$plugin, $reads->nonFileState, $reads->paths]);
            foreach ($this->getFiles()[$i] ?? [] as $file => $_) {
                $this->file_states->record($file);
                $dependencies[] = $file . "\0" . $this->file_states->getHash($file);
            }
        }

        return $this->cache_dependencies = $dependencies;
    }

    /**
     * Whether the caches would get another key now than from the first call of getCacheDependencies(): a file changed,
     * appeared or disappeared, or a plugin declares something else
     *
     * @param list<array{string, ?PluginFileReads}> $declarations what the plugins declare now
     */
    public function isOutdated(array $declarations): bool
    {
        // the real paths too
        clearstatcache(true);

        // with the states, so that only the files with another time or size are read again
        $current = new self($this->base_dir, $declarations, $this->file_states);

        return $current->getCacheDependencies() !== $this->getCacheDependencies();
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function getFiles(): array
    {
        if ($this->files === null) {
            $this->files = [];
            foreach ($this->patterns as $i => $patterns) {
                $files = [];
                foreach ($patterns as [$start, $reachable, $expression]) {
                    self::listFiles($start, $reachable, $expression, [], $files);
                }
                $this->files[$i] = $files;
            }
        }

        return $this->files;
    }

    /**
     * @param string $path absolute, with "\1" for `*` and "\2" for `?`
     * @return array{string, non-empty-string, non-empty-string} where the listing starts, and the expressions of the
     *     paths that are a match or can lead to one, and of the matches: the path and everything below it
     * @psalm-pure
     */
    private static function compile(string $path): array
    {
        $names = explode('/', rtrim($path, '/'));
        // nothing, or the drive on Windows
        $root = preg_quote(array_shift($names), '~');
        $start = (string) preg_replace("~/[^/]*[\1\2].*~s", '', $path);

        $reachable = '(?:/.*)?';
        $expression = '(?:/.*)?';
        $below = '(?:/.*)?';
        foreach (array_reverse($names) as $name) {
            if ($name === "\1\1") {
                $reachable = $below;
                $expression = '(?:/[^/]+)*' . $expression;
                continue;
            }

            $segment = '/' . strtr(preg_quote($name, '~'), ["\1" => '[^/]*', "\2" => '[^/]']);
            $reachable = '(?:' . $segment . $reachable . ')?';
            $expression = $segment . $expression;
        }

        return [
            // the root of the file system, or of a drive on Windows
            str_contains($start, '/') ? $start : $start . '/',
            '~^' . $root . $reachable . '$~isD',
            '~^' . $root . $expression . '$~isD',
        ];
    }

    /**
     * @param non-empty-string $reachable
     * @param non-empty-string $expression
     * @param list<string> $above the real paths of the directories the listing went through, the last one first: a link
     *     can lead back to one of them
     * @param array<string, string> $files
     */
    private static function listFiles(
        string $path,
        string $reachable,
        string $expression,
        array $above,
        array &$files,
    ): void {
        $real_path = $above === [] || is_link($path)
            ? Path::normalize((string) realpath($path))
            : rtrim($above[0], '/') . (string) strrchr($path, '/');

        if (is_file($path)) {
            if (preg_match($expression, $path) === 1) {
                $files[$path] = $real_path;
            }
        } elseif (is_dir($path) && !in_array($real_path, $above, true)) {
            $above = [$real_path, ...$above];
            $names = @scandir($path);
            foreach ($names === false ? [] : $names as $name) {
                $entry = rtrim($path, '/') . '/' . $name;
                if ($name !== '.' && $name !== '..' && preg_match($reachable, $entry) === 1) {
                    self::listFiles($entry, $reachable, $expression, $above, $files);
                }
            }
        }
    }
}
