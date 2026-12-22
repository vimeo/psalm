<?php

declare(strict_types=1);

namespace Psalm\Plugin;

use InvalidArgumentException;

use function str_replace;

/**
 * What a plugin reads besides the code Psalm gives it (see PluginInputsInterface)
 *
 * A path is relative to the directory of the config file, or absolute. It names a file, or a directory with everything
 * below it. `*` and `?` match inside one name, `**` any number of directories, none included. Write the names as the
 * plugin opens them: `Facts` and `facts` are two inputs where the file system tells them apart. The path does not have
 * to exist: `database/schema` is an input before the first schema dump is written.
 *
 * @api
 * @psalm-immutable
 */
final class PluginInputs
{
    /**
     * @param list<string> $files
     */
    private function __construct(
        public readonly array $files,
        public readonly string $key,
        public readonly bool $complete,
    ) {
    }

    /**
     * The plugin reads these files and nothing else of the project
     *
     * @param list<string> $files
     * @param string $key what stands for the inputs that are not files: a version, the hash of a remote schema
     * @psalm-pure
     */
    public static function only(array $files, string $key = ''): self
    {
        return new self(self::normalize($files), $key, true);
    }

    /**
     * The plugin reads these files, and others it cannot name: it boots the application, for example
     *
     * @param list<string> $files
     * @param string $key what stands for the inputs that are not files: a version, the hash of a remote schema
     * @psalm-pure
     */
    public static function atLeast(array $files, string $key = ''): self
    {
        return new self(self::normalize($files), $key, false);
    }

    /**
     * @param list<string> $files
     * @return list<string>
     * @psalm-pure
     */
    private static function normalize(array $files): array
    {
        $normalized = [];
        foreach ($files as $file) {
            if ($file === '') {
                throw new InvalidArgumentException('The path of an input is empty: it would be the whole project');
            }

            $normalized[] = str_replace('\\', '/', $file);
        }

        return $normalized;
    }
}
