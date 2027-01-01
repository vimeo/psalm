---
name: non-blocking-io
description: Use when writing or reviewing code in Psalm that reads or writes sockets, pipes or processes, waits for something, or runs in an event loop, i.e. the language server (Psalm\Internal\LanguageServer), the MCP server (Psalm\Internal\Mcp) and the worker pool (Psalm\Internal\Fork).
metadata:
  internal: "true"
---

# Non-blocking I/O

Nothing in a process that has an event loop blocks on another process: no editor, agent or worker may be able to stop
it by not reading, not answering or not closing its end.

| Don't | Do |
|---|---|
| `fread()`, `fgets()`, `fwrite()` on a socket or pipe | `ReadableResourceStream`, `WritableResourceStream`, `BufferedReader` of amphp/byte-stream |
| `stream_set_blocking($stream, true)` | a fiber per connection (`async()`), which a slow peer suspends alone |
| `stream_socket_client($uri, $_, $_, 5)` | `STREAM_CLIENT_CONNECT \| STREAM_CLIENT_ASYNC_CONNECT`, timeout `0` |
| `proc_open()`, `exec()` | `Amp\Process\Process`, reading stdout and stderr at the same time |
| `sleep()`, `usleep()`, polling | `Amp\delay()`, a `DeferredFuture`, `EventLoop::onReadable()` |
| `$future->await()` on a peer | `$future->await($cancellation)`, with a `TimeoutCancellation` and what to do when it expires |

Between processes, use [danog/ipc](https://github.com/danog/ipc) with `IpcServer::TYPE_UNIX`: any user of the machine can
connect to the TCP port it may use otherwise. Its messages are unserialized, so only in a directory that only the user
can enter.

Analysis and reads of source files are synchronous. Keep a synchronous call in the loop short (a few files), and run a
long one, such as the analysis of the project, in a process of its own.

## Pitfalls

- A forked worker inherits the event loop: it reads the input of its parent unless the callbacks of the parent are
  disabled, as `Pool` does.
- Workers can't be forked while the loop runs on a driver with a native handle. Set `StreamSelectDriver` before the loop
  starts, and before a stream is created: `EventLoop::setDriver()` drops the callbacks of the old driver.
- `Process::kill()` stops one process. Psalm restarts itself in a child process without Xdebug, and forks workers:
  `ProcessGroup::kill()` stops them all.
- `exit` waits for the processes that amphp started. Cancel and kill them first, also when a signal stops the process.
- On Windows, reading a pipe blocks the event loop. The MCP server handles one message at a time there.

## Tests

For each connection, test a peer that

- sends requests and never reads the answers, more of them than the socket buffers (200 KB on Linux);
- connects and sends nothing, and one that never answers;
- goes away in the middle, by closing its end and by a signal: check with `posix_kill($pid, 0)` that no process is left.

`PsalmMcpLanguageServerEndToEndTest` and `PoolTest::testTheWorkersDoNotReadTheInputOfTheParent()` have examples.
