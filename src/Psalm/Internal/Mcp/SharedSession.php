<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use Revolt\EventLoop;

use function array_pop;
use function chmod;
use function explode;
use function fclose;
use function feof;
use function file_exists;
use function fileowner;
use function fileperms;
use function fread;
use function function_exists;
use function fwrite;
use function hash;
use function is_dir;
use function mkdir;
use function posix_geteuid;
use function realpath;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_server;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function unlink;

/**
 * The codebase of a running language server, which psalm-mcp asks instead of loading the project a second time. It is
 * on a socket in a directory that only this user can enter. Not on Windows, nor without the posix extension.
 *
 * @internal
 */
final class SharedSession
{
    /** The time to read a connection that sends no line, in seconds */
    private const CONNECT_TIMEOUT = 1;

    /**
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly string $watcher,
        private readonly string $path,
    ) {
    }

    /**
     * Where the language server of the project with this config listens, null if it can't
     */
    public static function getPath(?string $config_path): ?string
    {
        if ($config_path === null || !function_exists('posix_geteuid')) {
            return null;
        }

        $dir = sys_get_temp_dir() . '/psalm-' . posix_geteuid();

        if (!is_dir($dir)) {
            @mkdir($dir, 0700);
        }

        // someone else may have created it first
        if (!is_dir($dir) || fileowner($dir) !== posix_geteuid() || ((int) fileperms($dir) & 0077) !== 0) {
            return null;
        }

        $key = (string) realpath($config_path) . "\0" . PSALM_VERSION;
        $path = $dir . '/' . substr(hash('sha256', $key), 0, 32) . '.sock';

        // the limit of macOS for the path of a socket
        return strlen($path) < 104 ? $path : null;
    }

    /**
     * Answers on the socket of the project, null if another process does that already
     */
    public static function listen(string $path, Worker $worker): ?self
    {
        if (file_exists($path)) {
            $running = @stream_socket_client('unix://' . $path, $_, $_, self::CONNECT_TIMEOUT);

            if ($running !== false) {
                fclose($running);
                return null;
            }

            // of a process that was killed
            @unlink($path);
        }

        $server = @stream_socket_server('unix://' . $path);

        if ($server === false) {
            return null;
        }

        chmod($path, 0600);
        stream_set_blocking($server, false);

        $watcher = EventLoop::onReadable($server, static function (string $_, mixed $server) use ($worker): void {
            /** @var resource $server */
            $client = @stream_socket_accept($server, 0);

            if ($client !== false) {
                self::serve($client, $worker);
            }
        });

        return new self($watcher, $path);
    }

    public function close(): void
    {
        EventLoop::cancel($this->watcher);
        @unlink($this->path);
    }

    /**
     * @param resource $client
     */
    private static function serve(mixed $client, Worker $worker): void
    {
        stream_set_blocking($client, false);
        $buffer = '';

        EventLoop::onReadable($client, static function (string $id, mixed $client) use ($worker, &$buffer): void {
            /** @var resource $client */
            $chunk = (string) fread($client, 65_536);

            if ($chunk === '' && feof($client)) {
                EventLoop::cancel($id);
                fclose($client);
                return;
            }

            $buffer .= $chunk;

            $lines = explode("\n", $buffer);
            $buffer = array_pop($lines);

            foreach ($lines as $line) {
                // the client reads nothing else than its answer, so the whole of it can be written at once
                stream_set_blocking($client, true);
                @fwrite($client, $worker->handle($line));
                stream_set_blocking($client, false);
            }
        });
    }
}
