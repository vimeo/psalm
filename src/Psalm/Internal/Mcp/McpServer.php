<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Closure;
use JsonException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Cli\IssueDocs;
use Revolt\EventLoop;
use Throwable;
use stdClass;

use function Amp\ByteStream\getStdin;
use function Amp\ByteStream\getStdout;
use function Amp\async;
use function array_column;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_map;
use function array_pop;
use function array_values;
use function explode;
use function extension_loaded;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function str_replace;
use function trim;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_OS_FAMILY;
use const SIGINT;
use const SIGTERM;

/**
 * A Model Context Protocol server: JSON-RPC messages, one per line, on stdin and stdout. Each message is handled in
 * its own fiber, so that a ping or a cancellation is answered while Psalm checks the project.
 *
 * @see https://modelcontextprotocol.io/specification
 * @internal
 */
final class McpServer
{
    /** The protocol versions this server speaks, newest first */
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    private const INSTRUCTIONS = <<<'TXT'
    Psalm, the static analyzer of this PHP project. After editing PHP files, call psalm_check with the files you changed
    and fix what it reports; before you finish, call psalm_check without paths, which checks the whole project like CI
    does. Its INFO issues are bugs as much as its errors: the errorLevel of psalm.xml only downgrades them. Fix
    those of the files you change, and offer the user to bring the project to errorLevel 1. To see the type Psalm infers
    for a variable or an expression, or what a name refers to and where it is declared, call psalm_inspect.
    psalm_references lists where a class, function, method, property or constant is used, psalm_symbols finds one by a
    part of its name, psalm_members lists what a type offers, and psalm_implementations lists what extends a class or
    overrides a method: use them instead of searching the text. psalm_trace shows the path of each taint issue from its
    source to its sink. psalm_explain prints the documentation of an issue type, with how to fix it. psalm_fix,
    psalm_rename and psalm_move show the diff of a change and write nothing: psalm_apply writes it. Paths are relative
    to the project root. Lines and columns start at 1.
    TXT;

    /**
     * The requests in progress, by id, to cancel them
     *
     * @var array<string, DeferredCancellation>
     */
    private array $requests = [];

    /**
     * Sends a notification to the client
     *
     * @var Closure(string): void|null
     */
    private ?Closure $notify = null;

    public function __construct(
        private readonly Tools $tools,
        private readonly float $progress_interval = 5,
    ) {
    }

    /**
     * @param Closure(string): void $notify
     * @psalm-external-mutation-free
     */
    public function setNotify(Closure $notify): void
    {
        $this->notify = $notify;
    }

    /**
     * Serves the client on stdin and stdout until it closes stdin
     */
    public function run(): void
    {
        // without the extension, or on Windows, a signal stops this process at once
        if (extension_loaded('pcntl')) {
            foreach ([SIGINT, SIGTERM] as $signal) {
                EventLoop::unreference(EventLoop::onSignal($signal, function (): void {
                    $this->stop();
                    // after the cancelled calls killed their processes, which the exit waits for
                    EventLoop::delay(0.1, static fn(): never => exit(0));
                }));
            }
        }

        $input = getStdin();
        $output = getStdout();
        $this->setNotify(static function (string $notification) use ($output): void {
            try {
                $output->write($notification . "\n");
            } catch (StreamException) {
                // the client is gone
            }
        });

        // on Windows, a read from a pipe blocks the event loop until the next message comes, so a response could only
        // be written after it: each message is handled before the next one is read
        $one_at_a_time = PHP_OS_FAMILY === 'Windows';

        /** @var array<int, Future<void>> $handlers */
        $handlers = [];
        $buffer = '';

        do {
            $chunk = $input->read();
            $buffer .= $chunk ?? "\n";
            $lines = explode("\n", $buffer);
            $buffer = array_pop($lines);

            foreach ($lines as $line) {
                $handler = async(function () use ($line, $output): void {
                    $response = $this->handleLine($line);

                    if ($response === null) {
                        return;
                    }

                    try {
                        $output->write($response . "\n");
                    } catch (StreamException) {
                        // the client is gone
                    }
                });

                if ($one_at_a_time) {
                    $handler->await();
                } else {
                    $handlers[] = $handler;
                }
            }

            $handlers = array_filter($handlers, static fn(Future $handler): bool => !$handler->isComplete());
        } while ($chunk !== null);

        // closing the input is how a client stops the server
        $this->stop();

        Future\awaitAll($handlers);
    }

    private function stop(): void
    {
        foreach ($this->requests as $request) {
            $request->cancel();
        }

        // the calls that wait for an answer get none
        $this->tools->close();
    }

    /**
     * The response to one line of input, null if it holds only notifications
     */
    public function handleLine(string $line): ?string
    {
        $line = trim($line);

        if ($line === '') {
            return null;
        }

        try {
            /** @var mixed $message */
            $message = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::encode(self::error(null, McpError::PARSE_ERROR, 'Parse error'));
        }

        // batches were part of the 2025-03-26 revision
        if (is_array($message) && $message !== [] && array_is_list($message)) {
            $responses = array_values(array_filter(Future\await(array_map(
                fn(mixed $item): Future => async($this->handleMessage(...), $item),
                $message,
            ))));

            return $responses === [] ? null : self::encode($responses);
        }

        $response = $this->handleMessage($message);

        return $response === null ? null : self::encode($response);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function handleMessage(mixed $message): ?array
    {
        if (!is_array($message) || !isset($message['method']) || !is_string($message['method'])) {
            // responses to requests this server never sends need no answer
            if (is_array($message) && (array_key_exists('result', $message) || array_key_exists('error', $message))) {
                return null;
            }

            return self::error(null, McpError::INVALID_REQUEST, 'Invalid Request');
        }

        if (!array_key_exists('id', $message)) {
            if ($message['method'] === 'notifications/cancelled') {
                $this->cancel($message['params'] ?? null);
            }

            // notifications: initialized, cancelled, roots changed, … need no answer
            return null;
        }

        /** @var mixed $id */
        $id = $message['id'];

        if (!is_int($id) && !is_string($id)) {
            return self::error(null, McpError::INVALID_REQUEST, 'Invalid Request: the id must be a string or a number');
        }

        /** @var mixed $params */
        $params = $message['params'] ?? [];

        if (!is_array($params)) {
            return self::error($id, McpError::INVALID_PARAMS, 'Invalid params');
        }

        $key = self::getRequestKey($id);
        $request = new DeferredCancellation();
        $this->requests[$key] = $request;

        try {
            $result = match ($message['method']) {
                'initialize' => $this->initialize($params),
                'ping' => new stdClass(),
                'tools/list' => ['tools' => self::getToolDefinitions()],
                'tools/call' => $this->callTool($params, $request->getCancellation()),
                default => throw new McpError(McpError::METHOD_NOT_FOUND, 'Method not found: ' . $message['method']),
            };
        } catch (McpError $e) {
            return self::error($id, $e->getCode(), $e->getMessage());
        } catch (CancelledException) {
            return null;
        } finally {
            if (($this->requests[$key] ?? null) === $request) {
                unset($this->requests[$key]);
            }
        }

        // a cancelled request gets no response, also if it was too late to stop it
        return $request->isCancelled() ? null : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function cancel(mixed $params): void
    {
        /** @var mixed $id */
        $id = is_array($params) ? $params['requestId'] ?? null : null;

        if (is_int($id) || is_string($id)) {
            ($this->requests[self::getRequestKey($id)] ?? null)?->cancel();
        }
    }

    /**
     * @psalm-pure
     */
    private static function getRequestKey(int|string $id): string
    {
        // the request 1 isn't the request "1"
        return (is_int($id) ? 'n' : 's') . $id;
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     * @psalm-pure
     */
    private function initialize(array $params): array
    {
        /** @var mixed $requested */
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => is_string($requested) && in_array($requested, self::PROTOCOL_VERSIONS, true)
                ? $requested
                : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'psalm', 'title' => 'Psalm', 'version' => PSALM_VERSION],
            'instructions' => str_replace("\n", ' ', self::INSTRUCTIONS),
        ];
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(array $params, Cancellation $cancellation): array
    {
        $name = $params['name'] ?? null;
        /** @var mixed $arguments */
        $arguments = $params['arguments'] ?? [];

        if (!is_string($name)) {
            throw new McpError(McpError::INVALID_PARAMS, 'Invalid params: `name` must be a string');
        }

        if (!is_array($arguments)) {
            throw new McpError(McpError::INVALID_PARAMS, 'Invalid params: `arguments` must be an object');
        }

        if (!in_array($name, array_column(self::getToolDefinitions(), 'name'), true)) {
            throw new McpError(McpError::INVALID_PARAMS, 'Unknown tool: ' . $name);
        }

        $progress = $this->startProgress($params);

        try {
            $text = $this->runTool($name, $arguments, $cancellation);
            $is_error = false;
        } catch (CancelledException $e) {
            throw $e;
        } catch (ToolError $e) {
            $text = $e->getMessage();
            $is_error = true;
        } catch (Throwable $e) {
            $text = 'Psalm crashed, this says nothing about the code: ' . $e::class . ': ' . $e->getMessage()
                . "\n" . $e->getTraceAsString();
            $is_error = true;
        } finally {
            if ($progress !== null) {
                EventLoop::cancel($progress);
            }
        }

        return [
            'content' => [['type' => 'text', 'text' => $text]],
            'isError' => $is_error,
        ];
    }

    /**
     * Tells the client that the call still runs, if it asks for that, so that its timeout starts again
     *
     * @param array<array-key, mixed> $params
     * @return string|null the timer
     */
    private function startProgress(array $params): ?string
    {
        /** @var mixed $meta */
        $meta = $params['_meta'] ?? null;
        /** @var mixed $token */
        $token = is_array($meta) ? $meta['progressToken'] ?? null : null;
        $notify = $this->notify;

        if ($notify === null || (!is_int($token) && !is_string($token))) {
            return null;
        }

        $count = 0;

        return EventLoop::repeat($this->progress_interval, function () use ($notify, $token, &$count): void {
            $count++;
            $notify(self::encode([
                'jsonrpc' => '2.0',
                'method' => 'notifications/progress',
                'params' => [
                    'progressToken' => $token,
                    'progress' => $count,
                    'message' => 'Psalm is running (' . (int) ((float) $count * $this->progress_interval) . ' s)',
                ],
            ]));
        });
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private function runTool(string $name, array $arguments, Cancellation $cancellation): string
    {
        if ($name === 'psalm_explain') {
            return self::explain(
                Arguments::getString($arguments, 'issue') ?? throw new ToolError('`issue` is required.'),
            );
        }

        return $this->tools->call($name, $arguments, $cancellation);
    }

    /**
     * The documentation page of an issue type, given as its name, its shortcode or its psalm.dev link
     */
    public static function explain(string $query): string
    {
        return IssueDocs::read($query) ?? throw new ToolError('`' . trim($query) . '` is not an issue type. Pass'
            . ' the type that Psalm reports, such as `PossiblyNullReference`, or its shortcode.');
    }

    /**
     * @return list<array<string, mixed>>
     * @psalm-pure
     */
    public static function getToolDefinitions(): array
    {
        $position = [
            'file' => [
                'type' => 'string',
                'description' => 'The PHP file, relative to the project root',
            ],
            'line' => [
                'type' => 'integer',
                'minimum' => 1,
                'description' => 'The line, starting at 1',
            ],
            'column' => [
                'type' => 'integer',
                'minimum' => 1,
                'description' => 'The column, starting at 1 (in bytes, as Psalm reports columns)',
            ],
            'text' => [
                'type' => 'string',
                'description' => 'Code on that line to point at instead of a column, e.g. `$user` or `getName`:'
                    . ' its first occurrence on the line',
            ],
        ];

        $read_only = ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];

        return [
            [
                'name' => 'psalm_check',
                'title' => 'Check PHP code with Psalm',
                'description' => 'Runs Psalm and returns the issues it reports, each with its location, issue type,'
                    . ' message and code snippet. Give the files or directories you changed for a fast check'
                    . ' (incremental, in memory). Without paths it checks the whole project, like CI does,'
                    . ' which also finds unused code and taint issues: do that before you finish.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'paths' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'Files or directories, relative to the project root. Omit to check'
                                . ' the whole project.',
                        ],
                        'types' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'Only report these issue types, such as `PossiblyNullReference`. Use it to'
                                . ' see the issues that a long result left out.',
                        ],
                        'show_info' => [
                            'type' => 'boolean',
                            'description' => 'Also report the issues that the errorLevel of psalm.xml downgrades to'
                                . ' INFO, which are bugs to fix too (default true). false shows only what fails the'
                                . ' run.',
                        ],
                    ],
                ],
                'annotations' => $read_only,
            ],
            [
                'name' => 'psalm_inspect',
                'title' => 'Inspect types and symbols',
                'description' => 'Shows what Psalm knows about the code at a position: the type it infers for each'
                    . ' variable and expression there, and for a class, function, method, property or constant,'
                    . ' its signature, docblock and where it is declared. Point at the code with `column` or `text`;'
                    . ' with neither, it lists everything on the line. Use it to find out why Psalm reports an'
                    . ' issue, instead of guessing a type.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => $position,
                    'required' => ['file', 'line'],
                ],
                'annotations' => $read_only,
            ],
            [
                'name' => 'psalm_references',
                'title' => 'Find references',
                'description' => 'Lists where a class, interface, trait, enum, function, method, property or class'
                    . ' constant is used in the project. Name it with `symbol` (fully qualified: `App\\User`,'
                    . ' `App\\User::getName`, `App\\User::$name`, `App\\User::ROLE`, `App\\format_name`), or point'
                    . ' at a use of it with `file`, `line` and `column` or `text`. The first call analyses the whole'
                    . ' project.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => [
                            'type' => 'string',
                            'description' => 'The fully qualified name of the symbol',
                        ],
                    ] + $position,
                ],
                'annotations' => $read_only,
            ],
            [
                'name' => 'psalm_symbols',
                'title' => 'Find symbols by name',
                'description' => 'Finds the classes, interfaces, traits, enums and functions whose name has the query'
                    . ' in it, and the methods, properties and constants of the project\'s classes, with where they are'
                    . ' declared. Use it to get the fully qualified name that the other tools need.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => [
                            'type' => 'string',
                            'description' => 'A part of the name in any case: `user`, or `user::get` for the members'
                                . ' of the classes named so',
                        ],
                    ],
                    'required' => ['query'],
                ],
                'annotations' => $read_only,
            ],
            [
                'name' => 'psalm_members',
                'title' => 'List the members of a type',
                'description' => 'Lists the methods (with their signatures), properties and constants of a class or of'
                    . ' another type, also the inherited and the magic ones, with the type arguments filled in. Give'
                    . ' the `type`, or point at an expression with `file`, `line` and `column` or `text`. Use it'
                    . ' instead of guessing what can be called on an object.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => [
                            'type' => 'string',
                            'description' => 'A fully qualified class (`App\\User`) or type (`ArrayObject<int,'
                                . ' App\\User>`)',
                        ],
                        'name' => [
                            'type' => 'string',
                            'description' => 'Only list the members whose name has this in it',
                        ],
                    ] + $position,
                ],
                'annotations' => $read_only,
            ],
            [
                'name' => 'psalm_implementations',
                'title' => 'Find implementations and overrides',
                'description' => 'Lists the classes that extend or implement a class or interface or use a trait, or'
                    . ' the methods that override or implement a method. Name it with `symbol` (`App\\User`,'
                    . ' `App\\User::getName`), or point at it with `file`, `line` and `column` or `text`.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => [
                            'type' => 'string',
                            'description' => 'The fully qualified name of the class or method',
                        ],
                    ] + $position,
                ],
                'annotations' => $read_only,
            ],
            [
                'name' => 'psalm_trace',
                'title' => 'Trace taint issues',
                'description' => 'Runs the taint analysis of the whole project and returns each security issue with'
                    . ' every step from the source (such as `$_GET`) to the sink, also those in the baseline.'
                    . ' Use it to find where to escape or validate the value.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => [
                            'type' => 'string',
                            'description' => 'Only the issues reported in this file, relative to the project root',
                        ],
                        'line' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'description' => 'Only the issues reported on this line',
                        ],
                        'types' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'Only these issue types, such as `TaintedSql`',
                        ],
                    ],
                ],
                'annotations' => $read_only,
            ],
            [
                'name' => 'psalm_fix',
                'title' => 'Fix issues automatically',
                'description' => 'Fixes the issues that Psalm knows how to fix, such as `MissingReturnType`,'
                    . ' `MissingParamType`, `UnusedVariable` or `RedundantCast`. Returns the diff and'
                    . ' writes nothing: psalm_apply writes it.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'types' => [
                            'type' => 'array',
                            'items' => ['type' => 'string', 'enum' => ProjectAnalyzer::getSupportedIssuesToFix()],
                            'description' => 'The issue types to fix',
                        ],
                        'paths' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'Only change these files or directories, relative to the project root',
                        ],
                    ],
                    'required' => ['types'],
                ],
                'annotations' => $read_only,
            ],
            [
                'name' => 'psalm_rename',
                'title' => 'Rename a symbol',
                'description' => 'Renames a class, or a method (with its overrides), property or class constant, and'
                    . ' the uses that Psalm finds in the project. Returns the diff and writes nothing: psalm_apply'
                    . ' writes it. It does not change names in strings and comments.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => [
                            'type' => 'string',
                            'description' => 'The fully qualified name: `App\\User`, `App\\User::getName`,'
                                . ' `App\\User::$name` or `App\\User::ROLE`',
                        ],
                        'to' => [
                            'type' => 'string',
                            'description' => 'The new name: fully qualified for a class, whose file is moved to it'
                                . ' (`App\\Model\\Customer`); for a member, its new name alone (`getFullName`)',
                        ],
                    ],
                    'required' => ['symbol', 'to'],
                ],
                'annotations' => $read_only,
            ],
            [
                'name' => 'psalm_move',
                'title' => 'Move symbols',
                'description' => 'Moves classes into a namespace, or static methods, static properties and constants'
                    . ' into another class, and changes their uses in the project. Returns the diff and'
                    . ' writes nothing: psalm_apply writes it.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbols' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'The fully qualified names: `App\\User` or `App\\User::create`',
                        ],
                        'into' => [
                            'type' => 'string',
                            'description' => 'The namespace for classes (`App\\Model`), or the class for members'
                                . ' (`App\\UserFactory`)',
                        ],
                    ],
                    'required' => ['symbols', 'into'],
                ],
                'annotations' => $read_only,
            ],
            [
                'name' => 'psalm_apply',
                'title' => 'Write a previewed change',
                'description' => 'Writes the change that psalm_fix, psalm_rename or psalm_move showed to the files,'
                    . ' unless they changed since. Psalm can\'t undo it.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'change' => [
                            'type' => 'string',
                            'description' => 'The number at the end of the preview',
                        ],
                    ],
                    'required' => ['change'],
                ],
                'annotations' => [
                    'readOnlyHint' => false,
                    'destructiveHint' => true,
                    'idempotentHint' => false,
                    'openWorldHint' => false,
                ],
            ],
            [
                'name' => 'psalm_explain',
                'title' => 'Explain an issue type',
                'description' => 'Returns the documentation of a Psalm issue type: what it means, an example, and'
                    . ' how to fix it.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'issue' => [
                            'type' => 'string',
                            'description' => 'The issue type (`PossiblyNullReference`), its shortcode (`78`) or its'
                                . ' link (`https://psalm.dev/078`)',
                        ],
                    ],
                    'required' => ['issue'],
                ],
                'annotations' => $read_only,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     * @psalm-pure
     */
    private static function error(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * @psalm-pure
     */
    private static function encode(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }
}
