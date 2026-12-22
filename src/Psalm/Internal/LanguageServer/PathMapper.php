<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer;

use function preg_match;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function ucfirst;

/**
 * Maps absolute paths with `/` separators between the file system of the client and that of the server
 *
 * @internal
 * @psalm-external-mutation-free
 */
final class PathMapper
{
    private readonly string $server_root;
    private ?string $client_root;

    /**
     * @psalm-mutation-free
     */
    public function __construct(string $server_root, ?string $client_root = null)
    {
        $this->server_root = $this->sanitizeFolderPath($server_root);
        $this->client_root = $this->sanitizeFolderPath($client_root);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function configureClientRoot(string $client_root): void
    {
        // ignore if preconfigured
        if ($this->client_root === null) {
            $this->client_root = $this->sanitizeFolderPath($client_root);
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function mapClientToServer(string $client_path): string
    {
        return $this->client_root === null
            ? $client_path
            : self::replaceRoot($client_path, $this->client_root, $this->server_root);
    }

    /**
     * @psalm-mutation-free
     */
    public function mapServerToClient(string $server_path): string
    {
        return $this->client_root === null
            ? $server_path
            : self::replaceRoot($server_path, $this->server_root, $this->client_root);
    }

    /**
     * @psalm-pure
     */
    private static function replaceRoot(string $path, string $root, string $new_root): string
    {
        // /app2 is not in /app, and c:/app is C:/app
        return str_starts_with(ucfirst($path) . '/', ucfirst($root) . '/')
            ? $new_root . substr($path, strlen($root))
            : $path;
    }

    /**
     * @return ($path is null ? null : string)
     * @psalm-pure
     */
    private function sanitizeFolderPath(?string $path): ?string
    {
        if ($path === null) {
            return $path;
        }
        if (preg_match('/^[a-z]:/i', $path)) {
            // the paths to map have `/` separators, also on Windows
            $path = str_replace('\\', '/', $path);
        }
        return rtrim($path, '/');
    }
}
