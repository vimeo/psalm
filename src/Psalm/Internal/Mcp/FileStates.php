<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use function array_keys;
use function filemtime;
use function filesize;
use function hash_file;
use function time;

/**
 * The modification time, size and hash of files, to tell which of them changed on disk
 *
 * @internal
 */
final class FileStates
{
    /**
     * The state of each file, and when it was read
     *
     * @var array<string, array{int, int, string, int}>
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

        // PHP reports modification times in seconds, so a file written again in the second it was read keeps its time
        if ($previous !== null && $previous[0] === $mtime && $previous[1] === $size && $mtime < $previous[3] - 1) {
            return false;
        }

        $hash = (string) @hash_file('xxh128', $file_path);
        $this->states[$file_path] = [$mtime, $size, $hash, $now];

        return $previous === null || $previous[2] !== $hash;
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
