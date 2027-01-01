<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Override;
use Psalm\Internal\Incremental\ReadRecorder;

use function hash;
use function str_starts_with;

/**
 * @internal
 */
final class FakeFileProvider extends FileProvider
{
    /**
     * @var array<string, string>
     */
    public array $fake_files = [];


    /**
     * @var array<string, true>
     */
    public array $fake_directories = [];

    /**
     * The contents of the open files, kept apart from the files like an editor's buffers: closing a file makes its
     * contents those of fake_files again
     *
     * @var array<string, string>
     */
    private array $open_buffers = [];

    #[Override]
    public function fileExists(string $file_path): bool
    {
        return parent::fileExists($file_path) || isset($this->fake_files[$file_path]);
    }

    #[Override]
    public function isDirectory(string $file_path): bool
    {
        return parent::isDirectory($file_path) || isset($this->fake_directories[$file_path]);
    }

    /** @psalm-external-mutation-free */
    #[Override]
    public function getContents(string $file_path, bool $go_to_source = false): string
    {
        if (ReadRecorder::$enabled) {
            ReadRecorder::$contents[$file_path] = true;
        }

        if (!$go_to_source) {
            if (isset($this->temp_files[$file_path])) {
                return $this->temp_files[$file_path]['content'];
            }

            if (isset($this->open_buffers[$file_path])) {
                return $this->open_buffers[$file_path];
            }
        }

        return $this->fake_files[$file_path] ?? parent::getContents($file_path, $go_to_source);
    }

    #[Override]
    public function getContentsHash(string $file_path): string
    {
        if (!isset($this->temp_files[$file_path])
            && (isset($this->open_buffers[$file_path]) || isset($this->fake_files[$file_path]))
        ) {
            return hash('xxh128', $this->open_buffers[$file_path] ?? $this->fake_files[$file_path]);
        }

        return parent::getContentsHash($file_path);
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function setContents(string $file_path, string $file_contents): void
    {
        $this->fake_files[$file_path] = $file_contents;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function setOpenContents(string $file_path, ?string $file_contents = null): void
    {
        if (isset($this->open_buffers[$file_path])) {
            $this->open_buffers[$file_path] = $file_contents ?? $this->fake_files[$file_path];
        } elseif (isset($this->fake_files[$file_path])) {
            $this->fake_files[$file_path] = $file_contents ?? $this->getContents($file_path, true);
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    #[Override]
    public function openFile(string $file_path, ?string $file_contents = null): void
    {
        parent::openFile($file_path, $file_contents);
        $file_contents ??= $this->fake_files[$file_path] ?? null;
        if ($file_contents !== null) {
            $this->open_buffers[$file_path] = $file_contents;
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    #[Override]
    public function closeFile(string $file_path): void
    {
        parent::closeFile($file_path);
        unset($this->open_buffers[$file_path]);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function registerFile(string $file_path, string $file_contents): void
    {
        $this->fake_files[$file_path] = $file_contents;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function deleteFile(string $file_path): void
    {
        unset($this->fake_files[$file_path]);
    }

    /**
     * @param array<string> $file_extensions
     * @param null|callable(string):bool $filter
     * @return list<string>
     */
    #[Override]
    public function getFilesInDir(string $dir_path, array $file_extensions, ?callable $filter = null): array
    {
        $file_paths = parent::getFilesInDir($dir_path, $file_extensions, $filter);

        foreach ($this->fake_files as $file_path => $_) {
            if (str_starts_with($file_path, $dir_path)) {
                $file_paths[] = $file_path;
            }
        }

        return $file_paths;
    }
}
