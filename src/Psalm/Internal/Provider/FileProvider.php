<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function hash;
use function hash_file;
use function in_array;
use function is_dir;
use function is_file;

use const DIRECTORY_SEPARATOR;

/**
 * @internal
 */
class FileProvider
{
    /**
     * @var array<string, array{version: ?int, content: string}>
     */
    protected array $temp_files = [];

    /**
     * @var array<string, string>
     */
    protected static array $open_files = [];

    /**
     * @var array<string, string>
     */
    protected array $open_files_paths = [];

    /**
     * The contents that an editor has for the file, or with $go_to_source those on disk
     *
     * @psalm-external-mutation-free
     */
    public function getContents(string $file_path, bool $go_to_source = false): string
    {
        if (\Psalm\Internal\ReadLog::$on) {
            \Psalm\Internal\ReadLog::$sources[$file_path] = true;
            \Psalm\Internal\ReadLog::trace('s:' . $file_path);
        }

        if (!$go_to_source) {
            if (isset($this->temp_files[$file_path])) {
                return $this->temp_files[$file_path]['content'];
            }

            if (isset(self::$open_files[$file_path])) {
                return self::$open_files[$file_path];
            }
        }

        /** @psalm-suppress ImpureFunctionCall */
        if (!file_exists($file_path)) {
            throw new UnexpectedValueException('File ' . $file_path . ' should exist to get contents');
        }

        /** @psalm-suppress ImpureFunctionCall */
        if (is_dir($file_path)) {
            throw new UnexpectedValueException('File ' . $file_path . ' is a directory');
        }

        /** @psalm-suppress ImpureFunctionCall */
        $file_contents = (string) file_get_contents($file_path);

        if (!isset($this->open_files_paths[$file_path])) {
            self::$open_files[$file_path] = $file_contents;
        }

        return $file_contents;
    }

    /**
     * The xxh128 hash of what getContents() returns, which a file read from disk is not kept for.
     */
    public function getContentsHash(string $file_path): string
    {
        if (\Psalm\Internal\ReadLog::$on) {
            \Psalm\Internal\ReadLog::$sources[$file_path] = true;
            \Psalm\Internal\ReadLog::trace('s:' . $file_path);
        }

        if (isset($this->temp_files[$file_path])) {
            return hash('xxh128', $this->temp_files[$file_path]['content']);
        }

        if (isset(self::$open_files[$file_path])) {
            return hash('xxh128', self::$open_files[$file_path]);
        }

        if (!file_exists($file_path)) {
            throw new UnexpectedValueException('File ' . $file_path . ' should exist to get contents');
        }

        if (is_dir($file_path)) {
            throw new UnexpectedValueException('File ' . $file_path . ' is a directory');
        }

        $hash = hash_file('xxh128', $file_path);

        if ($hash === false) {
            throw new UnexpectedValueException('File ' . $file_path . ' could not be read');
        }

        return $hash;
    }

    public function setContents(string $file_path, string $file_contents): void
    {
        if (isset(self::$open_files[$file_path])) {
            self::$open_files[$file_path] = $file_contents;
        }

        if (isset($this->temp_files[$file_path])) {
            $this->temp_files[$file_path] = [
                'version'=> null,
                'content' => $file_contents,
            ];
        }

        file_put_contents($file_path, $file_contents);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function setOpenContents(string $file_path, ?string $file_contents = null): void
    {
        if (isset(self::$open_files[$file_path])) {
            self::$open_files[$file_path] = $file_contents ?? $this->getContents($file_path, true);
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addTemporaryFileChanges(string $file_path, string $new_content, ?int $version = null): void
    {
        if (isset($this->temp_files[$file_path]) &&
            $version !== null &&
            $this->temp_files[$file_path]['version'] !== null &&
            $version < $this->temp_files[$file_path]['version']
        ) {
            return;
        }
        $this->temp_files[$file_path] = [
            'version' => $version,
            'content' => $new_content,
        ];
    }

    /**
     * @psalm-external-mutation-free
     */
    public function removeTemporaryFileChanges(string $file_path): void
    {
        unset($this->temp_files[$file_path]);
    }

    /**
     * @return array<string, string>
     */
    public function getOpenFilesPath(): array
    {
        return $this->open_files_paths;
    }

    /**
     * @param ?string $file_contents the text that the editor has for the file, which may not be on disk yet; null for
     *                               what is on disk
     * @psalm-external-mutation-free
     */
    public function openFile(string $file_path, ?string $file_contents = null): void
    {
        self::$open_files[$file_path] = $file_contents ?? $this->getContents($file_path, true);
        $this->open_files_paths[$file_path] = $file_path;
    }

    /**
     * Replaces the text that an editor has for its open files by the one on disk, where they differ
     *
     * @return list<string> the files that differ
     */
    public function useDiskContents(): array
    {
        $replaced = [];

        foreach ($this->open_files_paths as $file_path) {
            if (!is_file($file_path)) {
                continue;
            }

            $contents = (string) file_get_contents($file_path);

            if ($contents !== $this->getContents($file_path)) {
                $replaced[] = $file_path;
                self::$open_files[$file_path] = $contents;
                unset($this->temp_files[$file_path]);
            }
        }

        return $replaced;
    }

    /**
     * Drops the contents read from disk, so that the next read gets what the file holds now. A file open in the editor
     * keeps the contents of the editor.
     *
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public function forgetContents(string $file_path): void
    {
        if (!isset($this->open_files_paths[$file_path])) {
            unset(self::$open_files[$file_path]);
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function isOpen(string $file_path): bool
    {
        return isset($this->temp_files[$file_path]) || isset(self::$open_files[$file_path]);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function closeFile(string $file_path): void
    {
        unset(
            $this->temp_files[$file_path],
            self::$open_files[$file_path],
            $this->open_files_paths[$file_path],
        );
    }

    public function fileExists(string $file_path): bool
    {
        if (\Psalm\Internal\ReadLog::$on) {
            \Psalm\Internal\ReadLog::$paths[$file_path] = true;
            \Psalm\Internal\ReadLog::trace('e:' . $file_path);
        }

        return file_exists($file_path);
    }

    public function isDirectory(string $file_path): bool
    {
        if (\Psalm\Internal\ReadLog::$on) {
            \Psalm\Internal\ReadLog::$paths[$file_path] = true;
            \Psalm\Internal\ReadLog::trace('e:' . $file_path);
        }

        return is_dir($file_path);
    }

    /**
     * @param array<string> $file_extensions
     * @param null|callable(string):bool $filter
     * @return list<string>
     */
    public function getFilesInDir(string $dir_path, array $file_extensions, ?callable $filter = null): array
    {
        $file_paths = [];

        $iterator = new RecursiveDirectoryIterator(
            $dir_path,
            FilesystemIterator::CURRENT_AS_PATHNAME | FilesystemIterator::SKIP_DOTS,
        );

        if ($filter !== null) {
            $iterator = new RecursiveCallbackFilterIterator(
                $iterator,
                /** @param mixed $_ */
                static function (
                    SplFileInfo|string $current,
                    mixed $_,
                    RecursiveIterator $iterator,
                ) use ($filter): bool {
                    $path = (string) $current;

                    if ($iterator->hasChildren()) {
                        $path .= DIRECTORY_SEPARATOR;
                    }

                    return $filter($path);
                },
            );
        }

        /** @var RecursiveDirectoryIterator */
        $iterator = new RecursiveIteratorIterator($iterator);
        $iterator->rewind();

        while ($iterator->valid()) {
            $extension = $iterator->getExtension();
            if (in_array($extension, $file_extensions, true)) {
                $file_paths[] = (string)$iterator->getRealPath();
            }

            $iterator->next();
        }

        return $file_paths;
    }
}
