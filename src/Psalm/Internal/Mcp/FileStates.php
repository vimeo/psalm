<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use function array_keys;
use function filectime;
use function filemtime;
use function filesize;
use function hash_file;
use function max;
use function time;

/**
 * The modification and change times, size and hash of files, to tell which of them changed on disk
 *
 * @internal
 */
final class FileStates
{
    /**
     * The modification time, size and hash of each file, when they were read, and the time of the last change of the
     * file, which unlike the modification time can't be set
     *
     * @var array<string, array{int, int, string, int, int}>
     */
    private array $states = [];

    /**
     * Records the state of a file, and tells whether its contents changed since it was last recorded
     */
    public function record(string $file_path): bool
    {
        $previous = $this->states[$file_path] ?? null;
        $now = time();
        $mtime = (int) @filemtime($file_path);
        $size = (int) @filesize($file_path);
        $ctime = (int) @filectime($file_path);

        // PHP reports these times in seconds, so a file written again in the second it was read keeps them
        if ($previous !== null
            && $previous[0] === $mtime
            && $previous[1] === $size
            && $previous[4] === $ctime
            && max($mtime, $ctime) < $previous[3] - 1
        ) {
            return false;
        }

        $hash = (string) @hash_file('xxh128', $file_path);
        $this->states[$file_path] = [$mtime, $size, $hash, $now, $ctime];

        return $previous === null || $previous[2] !== $hash;
    }

    /**
     * The hash of the file when it was last recorded, empty if it could not be read
     *
     * @psalm-mutation-free
     */
    public function getHash(string $file_path): string
    {
        return $this->states[$file_path][2] ?? '';
    }

    /**
     * Whether the file was written from a time on, up to when its state was read
     *
     * @psalm-mutation-free
     */
    public function isWrittenSince(string $file_path, int $time): bool
    {
        $state = $this->states[$file_path] ?? null;

        return $state !== null && $state[0] >= $time && $state[0] <= $state[3];
    }

    /**
     * @psalm-mutation-free
     */
    public function has(string $file_path): bool
    {
        return isset($this->states[$file_path]);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function forget(string $file_path): void
    {
        unset($this->states[$file_path]);
    }

    /**
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getFiles(): array
    {
        return array_keys($this->states);
    }
}
