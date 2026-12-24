<?php

declare(strict_types=1);

namespace Psalm\Plugin;

use InvalidArgumentException;

use function str_replace;

/**
 * What a plugin reads besides the code Psalm gives it (see PluginFileReadsInterface)
 *
 * A path is relative to the directory of the config file, or absolute. It names a file, or a directory with everything
 * below it. `*` and `?` match inside one name, `**` any number of directories, none included. Write the names as the
 * plugin opens them: `Facts` and `facts` are two files where the file system tells them apart. The path does not have
 * to exist: name `database/schema` before the first schema dump is written, too.
 *
 * @api
 * @psalm-immutable
 */
final class PluginFileReads
{
    /**
     * @param list<string> $paths
     */
    private function __construct(
        public readonly array $paths,
        public readonly string $nonFileState,
        public readonly bool $exhaustive,
    ) {
    }

    /**
     * The plugin reads these files and nothing else of the project
     *
     * @param list<string> $paths
     * @param string $nonFileState what else the plugin depends on: an environment variable, the hash of a remote schema
     * @psalm-pure
     */
    public static function only(array $paths, string $nonFileState = ''): self
    {
        return new self(self::normalize($paths), $nonFileState, true);
    }

    /**
     * The plugin reads these files, and others it cannot name: it boots the application, for example
     *
     * @param list<string> $paths
     * @param string $nonFileState what else the plugin depends on: an environment variable, the hash of a remote schema
     * @psalm-pure
     */
    public static function atLeast(array $paths, string $nonFileState = ''): self
    {
        return new self(self::normalize($paths), $nonFileState, false);
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     * @psalm-pure
     */
    private static function normalize(array $paths): array
    {
        $normalized = [];
        foreach ($paths as $path) {
            if ($path === '') {
                throw new InvalidArgumentException('A path is empty: it would be the whole project');
            }

            $normalized[] = str_replace('\\', '/', $path);
        }

        return $normalized;
    }
}
