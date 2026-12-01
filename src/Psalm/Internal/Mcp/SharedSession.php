<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use Amp\ByteStream\ReadableResourceStream;
use Amp\ByteStream\WritableResourceStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Ipc\IpcServer;
use Amp\Ipc\IpcServerException;
use Amp\Ipc\Sync\ChannelException;
use Amp\Ipc\Sync\ChannelledSocket;
use Amp\Ipc\Sync\SerializationException;
use Amp\Sync\LocalMutex;
use Amp\Sync\Mutex;
use Psalm\Internal\Fork\Snapshot;
use RuntimeException;

use function Amp\async;
use function extension_loaded;
use function hash;
use function is_dir;
use function is_string;
use function lstat;
use function mkdir;
use function posix_geteuid;
use function realpath;
use function stream_socket_client;
use function strlen;
use function substr;
use function sys_get_temp_dir;

use const STREAM_CLIENT_ASYNC_CONNECT;
use const STREAM_CLIENT_CONNECT;

/**
 * The codebase of a running language server, which psalm-mcp asks instead of loading the project a second time. It is
 * on a socket in a directory that only this user can enter. Not on Windows, nor without the posix and pcntl
 * extensions.
 *
 * @internal
 */
final class SharedSession
{
    /**
     * @psalm-mutation-free
     */
    private function __construct(private readonly IpcServer $server)
    {
    }

    /**
     * Where the language server of the project with this config listens, null if it can't
     */
    public static function getPath(?string $config_path): ?string
    {
        if ($config_path === null || !extension_loaded('posix') || !extension_loaded('pcntl')) {
            return null;
        }

        $dir = sys_get_temp_dir() . '/psalm-' . posix_geteuid();

        if (!is_dir($dir)) {
            @mkdir($dir, 0700);
        }

        // someone else may have created it first, also as a symlink
        $stat = @lstat($dir);

        if ($stat === false || $stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0170777) !== 0040700) {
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
    public static function listen(string $path, Session $session): ?self
    {
        // the server replaces the socket, which can be one of a process that was killed
        $running = self::connect($path);

        if ($running !== null) {
            $running->disconnect();
            return null;
        }

        try {
            // only a Unix socket: any user of the machine can connect to a TCP port
            $server = new IpcServer($path, IpcServer::TYPE_UNIX);
        } catch (IpcServerException) {
            return null;
        }

        $server->unreference();

        // one copy of this process at a time
        $mutex = new LocalMutex();

        async(static function () use ($server, $session, $mutex): void {
            while ($client = $server->accept()) {
                async(self::serve(...), $client, $session, $mutex)->ignore();
            }
        })->ignore();

        return new self($server);
    }

    public function close(): void
    {
        $this->server->close();
    }

    /**
     * A connection to the language server that listens at the path, null if none does
     */
    public static function connect(string $path): ?ChannelledSocket
    {
        // not the connect() of danog/ipc, which blocks while many clients wait
        $client = @stream_socket_client(
            'unix://' . $path,
            $_,
            $_,
            0,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
        );

        return $client === false
            ? null
            : new ChannelledSocket(new ReadableResourceStream($client), new WritableResourceStream($client));
    }

    /**
     * In a fiber of its own: a client that doesn't read its answers suspends only that
     */
    private static function serve(ChannelledSocket $client, Session $session, Mutex $mutex): void
    {
        try {
            $next = async($client->receive(...));

            while (true) {
                /** @var mixed $call */
                $call = $next->await();

                if (!is_string($call)) {
                    break;
                }

                $client->send(Worker::encode(Worker::ACCEPTED, ''));

                // what the client sends next, or that it is gone
                $next = async($client->receive(...));
                $cancellation = new DeferredCancellation();
                $next->map(static function (mixed $message) use ($cancellation): void {
                    if (!is_string($message)) {
                        $cancellation->cancel();
                    }
                })->catch(static fn() => $cancellation->cancel())->ignore();

                $client->send(self::answer($call, $session, $mutex, $cancellation->getCancellation()));
            }
        } catch (ChannelException | SerializationException | CancelledException) {
            // the client is gone, or sent something else than a call
        } finally {
            $client->disconnect();
        }
    }

    /**
     * The answer is found in a copy of this process, which goes on serving the editor
     */
    private static function answer(string $call, Session $session, Mutex $mutex, Cancellation $cancellation): string
    {
        $lock = $mutex->acquire();

        try {
            return Snapshot::run(
                static function () use ($call, $session): string {
                    $session->detachFromEditor();

                    return (new Worker($session))->handle($call);
                },
                $cancellation,
            );
        } catch (RuntimeException $e) {
            return Worker::encode(
                Worker::ERROR,
                'Psalm crashed, this says nothing about the code: ' . $e->getMessage(),
            );
        } finally {
            $lock->release();
        }
    }
}
