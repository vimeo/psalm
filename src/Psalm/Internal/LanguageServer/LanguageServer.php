<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer;

use AdvancedJsonRpc\Dispatcher;
use AdvancedJsonRpc\Error;
use AdvancedJsonRpc\ErrorCode;
use AdvancedJsonRpc\ErrorResponse;
use AdvancedJsonRpc\Request;
use AdvancedJsonRpc\Response;
use AdvancedJsonRpc\SuccessResponse;
use Amp\Sync\LocalMutex;
use Amp\Sync\Mutex;
use Closure;
use Fiber;
use InvalidArgumentException;
use JsonMapper;
use LanguageServerProtocol\ClientCapabilities;
use LanguageServerProtocol\ClientInfo;
use LanguageServerProtocol\CodeDescription;
use LanguageServerProtocol\CompletionOptions;
use LanguageServerProtocol\Diagnostic;
use LanguageServerProtocol\DiagnosticSeverity;
use LanguageServerProtocol\InitializeResult;
use LanguageServerProtocol\InitializeResultServerInfo;
use LanguageServerProtocol\LogMessage;
use LanguageServerProtocol\MessageType;
use LanguageServerProtocol\Position;
use LanguageServerProtocol\Range;
use LanguageServerProtocol\SaveOptions;
use LanguageServerProtocol\ServerCapabilities;
use LanguageServerProtocol\SignatureHelpOptions;
use LanguageServerProtocol\TextDocumentSyncKind;
use LanguageServerProtocol\TextDocumentSyncOptions;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\ErrorBaseline;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\BaselineMatcher;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Cli\Mcp;
use Psalm\Internal\Cli\ProjectBootstrap;
use Psalm\Internal\Cli\ProjectBootstrapException;
use Psalm\Internal\CliUtils;
use Psalm\Internal\Composer;
use Psalm\Internal\Fork\Snapshot;
use Psalm\Internal\LanguageServer\Provider\InMemoryProjectCacheProvider;
use Psalm\Internal\LanguageServer\Server\TextDocument as ServerTextDocument;
use Psalm\Internal\LanguageServer\Server\Workspace as ServerWorkspace;
use Psalm\Internal\Mcp\Session;
use Psalm\Internal\Mcp\SharedSession;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver\StreamSelectDriver;
use Symfony\Component\Filesystem\Path;
use Throwable;

use function array_column;
use function array_combine;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_map;
use function array_reduce;
use function array_shift;
use function array_unshift;
use function array_values;
use function cli_set_process_title;
use function explode;
use function fwrite;
use function gc_mem_caches;
use function get_object_vars;
use function getcwd;
use function hrtime;
use function implode;
use function is_array;
use function is_object;
use function is_string;
use function json_encode;
use function max;
use function min;
use function parse_url;
use function rawurlencode;
use function realpath;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_server;
use function substr;
use function substr_count;
use function trim;
use function uniqid;
use function urldecode;

use const JSON_PRETTY_PRINT;
use const PHP_EOL;
use const PHP_URL_PATH;
use const STDERR;
use const STDIN;
use const STDOUT;

/**
 * @psalm-api
 * @internal
 */
final class LanguageServer extends Dispatcher
{
    /**
     * Handles textDocument/* method calls
     */
    public ?ServerTextDocument $textDocument = null;

    /**
     * Handles workspace/* method calls
     */
    public ?ServerWorkspace $workspace = null;

    public ?ClientInfo $clientInfo = null;

    public LanguageClient $client;

    public ?ClientCapabilities $clientCapabilities = null;

    public ?string $trace = null;

    /**
     * The timer of the debounced analysis
     */
    private string $pendingAnalysisToken = '';

    /**
     * The files waiting for analysis, with the document version to publish their diagnostics for and the time, in
     * seconds of now(), after which they are analyzed
     *
     * @var array<string, array{uri: string, version: ?int, deadline: float}>
     */
    private array $pendingAnalysis = [];

    /**
     * The latest text of the files whose last change is over the on-change line limit. It replaces the analyzed text
     * only when an analysis follows, so that requests keep reading the text the file maps are made from.
     *
     * @var array<string, array{uri: string, text: string, version: ?int}>
     */
    private array $skippedChanges = [];

    /** The findUnusedVariables setting that the cached results of the methods are for, null before one is applied */
    private ?bool $appliedFindUnusedVariables = null;

    /** @var array<string,array<string,array{o:int, s: list<string>}>> */
    private array $issue_baseline = [];

    /**
     * The files that are analyzed now, whose diagnostics are published afterwards
     *
     * @var array<string, string>
     */
    private array $analyzedFiles = [];

    /**
     * The number of running requests about each file, whose analysis is kept until they end
     *
     * @var array<string, int>
     */
    private array $requestedFiles = [];

    /** Held by the analysis */
    private readonly Mutex $analysis_mutex;

    private bool $is_initializing = false;

    /** @var list<Message> */
    private array $messages_after_initialize = [];

    /** What psalm-mcp asks, if this process is the one that shares its codebase */
    private ?SharedSession $shared_session = null;

    /**
     * This should actually be a private property on `parent`
     *
     * @psalm-suppress UnusedProperty
     */
    protected JsonMapper $mapper;

    public function __construct(
        protected ProtocolReader $protocolReader,
        protected ProtocolWriter $protocolWriter,
        protected ProjectAnalyzer $project_analyzer,
        protected Codebase $codebase,
        ClientConfiguration $clientConfiguration,
        Progress $progress,
        protected PathMapper $path_mapper,
    ) {
        parent::__construct($this, '/');

        $this->analysis_mutex = new LocalMutex();
        $progress->setServer($this);
        $this->protocolReader->on(
            'close',
            function (): never {
                $this->shutdown();
                $this->exit();
            },
        );
        $this->protocolReader->on(
            'message',
            function (Message $msg): void {
                // started at once, so that the messages are handled in their order until one waits for an analysis
                if ($this->is_initializing) {
                    $this->messages_after_initialize[] = $msg;
                } else {
                    (new Fiber($this->handleMessage(...)))->start($msg);
                }
            },
        );

        $this->protocolReader->on(
            'readMessageGroup',
            static function (): void {
                //$this->verboseLog('Received message group');
                //$this->doAnalysis();
            },
        );

        $this->client = new LanguageClient($protocolReader, $protocolWriter, $this, $clientConfiguration);


        $this->logInfo("Psalm Language Server ".PSALM_VERSION." has started.");
    }

    private function handleMessage(Message $msg): void
    {
        if (!$msg->body) {
            return;
        }

        // Ignore responses, this is the handler for requests and notifications
        if (Response::isResponse($msg->body)) {
            return;
        }

        $is_initialize = $msg->body instanceof Request && $msg->body->method === 'initialize';
        $this->is_initializing = $is_initialize;

        $result = null;
        $error = null;
        try {
            // Invoke the method handler to get a result
            $result = $this->dispatch($msg->body);
        } catch (Error $e) {
            // If a ResponseError is thrown, send it back in the Response
            $error = $e;
        } catch (Throwable $e) {
            // If an unexpected error occurred, send back an INTERNAL_ERROR error response
            $error = new Error(
                (string) $e,
                ErrorCode::INTERNAL_ERROR,
                null,
                $e,
            );
        }
        if ($error !== null) {
            $this->logError($error->message);
        }
        // Only send a Response for a Request
        // Notifications do not send Responses
        /**
         * @psalm-suppress UndefinedPropertyFetch
         * @psalm-suppress MixedArgument
         */
        if (Request::isRequest($msg->body)) {
            if ($error !== null) {
                $responseBody = new ErrorResponse($msg->body->id, $error);
            } else {
                $responseBody = new SuccessResponse($msg->body->id, $result);
            }
            $this->protocolWriter->write(new Message($responseBody));
        }

        if ($is_initialize) {
            $this->is_initializing = false;

            foreach ($this->messages_after_initialize as $message) {
                (new Fiber($this->handleMessage(...)))->start($message);
            }

            $this->messages_after_initialize = [];
        }
    }

    /**
     * Start the Server
     *
     * @param int<1, max> $scan_threads
     */
    public static function run(
        Config $config,
        ClientConfiguration $clientConfiguration,
        string $base_dir,
        PathMapper $path_mapper,
        bool $inMemory = false,
        int $scan_threads = 1,
    ): void {
        // can't fork while the event loop runs on a driver with a native handle (see Pool)
        if (EventLoop::getDriver()->getHandle() !== null) {
            EventLoop::setDriver(new StreamSelectDriver());
        }

        $progress = new Progress();

        CliUtils::initCachePhpVersion([], $config);

        if ($inMemory) {
            $providers = new Providers(
                new FileProvider,
                new ParserCacheProvider($config, CacheMode::Memory),
                new FileStorageCacheProvider($config, Composer::getLockFile($base_dir), CacheMode::Memory),
                new ClassLikeStorageCacheProvider($config, Composer::getLockFile($base_dir), CacheMode::Memory),
                new FileReferenceCacheProvider($config, Composer::getLockFile($base_dir), CacheMode::Memory),
                new InMemoryProjectCacheProvider,
            );
        } else {
            $providers = new Providers(
                new FileProvider,
                new ParserCacheProvider($config),
                new FileStorageCacheProvider($config, Composer::getLockFile($base_dir)),
                new ClassLikeStorageCacheProvider($config, Composer::getLockFile($base_dir)),
                new FileReferenceCacheProvider($config, Composer::getLockFile($base_dir)),
                new ProjectCacheProvider(),
            );
        }

        $codebase = new Codebase(
            $config,
            $providers,
            $progress,
        );

        $codebase->language_server = true;

        if ($config->find_unused_variables) {
            $codebase->reportUnusedVariables();
        }

        if ($clientConfiguration->findUnusedCode) {
            $codebase->reportUnusedCode($clientConfiguration->findUnusedCode);
        }

        $project_analyzer = new ProjectAnalyzer(
            $config,
            $providers,
            null,
            [],
            1,
            $scan_threads,
            $progress,
            $codebase,
        );

        CliUtils::initPhpVersion([], $config, $project_analyzer);

        $project_analyzer->onchange_line_limit = $clientConfiguration->onchangeLineLimit;

        @cli_set_process_title('Psalm ' . PSALM_VERSION . ' - PHP Language Server');

        if (!$clientConfiguration->TCPServerMode && $clientConfiguration->TCPServerAddress) {
            // Connect to a TCP server
            $socket = @stream_socket_client('tcp://' . $clientConfiguration->TCPServerAddress, $errno, $errstr);
            if ($socket === false) {
                fwrite(STDERR, "Could not connect to language client. Error $errno\n$errstr" . PHP_EOL);
                exit(1);
            }
            stream_set_blocking($socket, false);
            new self(
                new ProtocolStreamReader($socket),
                new ProtocolStreamWriter($socket),
                $project_analyzer,
                $codebase,
                $clientConfiguration,
                $progress,
                $path_mapper,
            );
            EventLoop::run();
        } elseif ($clientConfiguration->TCPServerMode && $clientConfiguration->TCPServerAddress) {
            // Run a TCP Server
            $tcpServer = @stream_socket_server('tcp://' . $clientConfiguration->TCPServerAddress, $errno, $errstr);
            if ($tcpServer === false) {
                fwrite(
                    STDERR,
                    "Could not listen on {$clientConfiguration->TCPServerAddress}. Error $errno\n$errstr" . PHP_EOL,
                );
                exit(1);
            }
            fwrite(STDOUT, "Server listening on {$clientConfiguration->TCPServerAddress}\n");

            while ($socket = stream_socket_accept($tcpServer, -1)) {
                fwrite(STDOUT, "Connection accepted\n");
                stream_set_blocking($socket, false);
                //we only accept one connection.
                //An exit notification will terminate the server
                new LanguageServer(
                    new ProtocolStreamReader($socket),
                    new ProtocolStreamWriter($socket),
                    $project_analyzer,
                    $codebase,
                    $clientConfiguration,
                    $progress,
                    $path_mapper,
                );
                EventLoop::run();
            }
        } else {
            // Use STDIO
            stream_set_blocking(STDIN, false);
            new LanguageServer(
                new ProtocolStreamReader(STDIN),
                new ProtocolStreamWriter(STDOUT),
                $project_analyzer,
                $codebase,
                $clientConfiguration,
                $progress,
                $path_mapper,
            );
            EventLoop::run();
        }
    }

    /**
     * The initialize request is sent as the first request from the client to the server.
     *
     * @param ClientCapabilities $capabilities The capabilities provided by the client (editor)
     * Is null if the process has not been started by another process. If the parent process is
     * not alive then the server should exit (see exit notification) its process.
     * @param ClientInfo|null $clientInfo Information about the client
     * @param string|null $trace The initial trace setting. If omitted trace is disabled ('off').
     * @param string|null $workDoneToken The token to be used to report progress during init.
     * @param mixed $initializationOptions settings, as the psalm section of the client configuration takes them
     * @psalm-return InitializeResult
     */
    public function initialize(
        ClientCapabilities $capabilities,
        ?ClientInfo $clientInfo = null,
        ?string $rootUri = null,
        ?string $trace = null,
        ?string $workDoneToken = null,
        mixed $initializationOptions = null,
    ): InitializeResult {
        $this->clientInfo = $clientInfo;
        $this->clientCapabilities = $capabilities;
        $this->trace = $trace;

        $this->client->applySettings(match (true) {
            is_object($initializationOptions) && isset($initializationOptions->psalm)
                => $initializationOptions->psalm,
            is_array($initializationOptions) && isset($initializationOptions['psalm'])
                => $initializationOptions['psalm'],
            default => null,
        });

        if ($rootUri !== null) {
            $this->path_mapper->configureClientRoot($this->getPathPart($rootUri));
        }

        $progress = $this->client->makeProgress($workDoneToken ?? uniqid('tkn', true));

        $this->logInfo("Initializing...");
        $progress->begin('Psalm', 'initializing');

        $session = $this->createSharedSession();

        $this->project_analyzer->serverMode($this);

        $this->logInfo("Initializing: Getting code base...");
        $progress->update('getting code base');

        $this->logInfo("Initializing: Scanning files ({$this->project_analyzer->scanThreads} Threads)...");
        $progress->update('scanning files');
        $this->codebase->scanFiles($this->project_analyzer->scanThreads);

        $this->logInfo("Initializing: Registering stub files...");
        $progress->update('registering stub files');
        $this->codebase->config->visitStubFiles($this->codebase, $this->project_analyzer->progress);

        $this->codebase->config->eventDispatcher->dispatchAfterCodebasePopulated(
            new AfterCodebasePopulatedEvent($this->codebase),
        );

        // PHP keeps the pages of the small values that the scan freed for values of their size, until the process ends
        gc_mem_caches();

        if ($session !== null) {
            $session->setReady();
            $path = SharedSession::getPath($this->codebase->config->source_filename);
            $this->shared_session = $path === null ? null : SharedSession::listen($path, $session);
        }

        if ($this->textDocument === null) {
            $this->textDocument = new ServerTextDocument(
                $this,
                $this->codebase,
            );
        }

        if ($this->workspace === null) {
            $this->workspace = new ServerWorkspace(
                $this,
                $this->codebase,
                $this->project_analyzer,
            );
        }

        $serverCapabilities = new ServerCapabilities();

        $textDocumentSyncOptions = new TextDocumentSyncOptions();

        //Open and close notifications are sent to the server.
        $textDocumentSyncOptions->openClose = true;

        $saveOptions = new SaveOptions();
        //The client is supposed to include the content on save.
        $saveOptions->includeText = true;
        $textDocumentSyncOptions->save = $saveOptions;

        /**
         * Change notifications are sent to the server. See
         * TextDocumentSyncKind.None, TextDocumentSyncKind.Full and
         * TextDocumentSyncKind.Incremental. If omitted it defaults to
         * TextDocumentSyncKind.None.
         */
        /**
         * Documents are synced by always sending the full content of the document, also while onchangeLineLimit is 0,
         * so that the setting can turn on-change analysis on again.
         */
        $textDocumentSyncOptions->change = TextDocumentSyncKind::FULL;

        /**
         * Defines how text documents are synced. Is either a detailed structure
         * defining each notification or for backwards compatibility the
         * TextDocumentSyncKind number. If omitted it defaults to
         * `TextDocumentSyncKind.None`.
         */
        $serverCapabilities->textDocumentSync = $textDocumentSyncOptions;

        /**
         * The server provides document symbol support.
         * Support "Find all symbols"
         */
        $serverCapabilities->documentSymbolProvider = true;
        /**
         * The server provides workspace symbol support.
         * Support "Find all symbols in workspace"
         */
        $serverCapabilities->workspaceSymbolProvider = false;
        /**
         * The server provides goto definition support.
         * Support "Go to definition"
         */
        $serverCapabilities->definitionProvider = true;
        /**
         * The server provides find references support.
         * Support "Find all references"
         */
        $serverCapabilities->referencesProvider = false;
        /**
         * The server provides hover support.
         * Support "Hover"
         */
        $serverCapabilities->hoverProvider = true;

        /**
         * The server provides completion support.
         * Support "Completion"
         *
         * Always, so that the provideCompletion setting can turn it on after the start; completion() answers nothing
         * while it is off.
         */
        $serverCapabilities->completionProvider = new CompletionOptions();
        /**
         * The server provides support to resolve additional
         * information for a completion item.
         */
        $serverCapabilities->completionProvider->resolveProvider = false;
        /**
         * Most tools trigger completion request automatically without explicitly
         * requesting it using a keyboard shortcut (e.g. Ctrl+Space). Typically they
         * do so when the user starts to type an identifier. For example if the user
         * types `c` in a JavaScript file code complete will automatically pop up
         * present `console` besides others as a completion item. Characters that
         * make up identifiers don't need to be listed here.
         *
         * If code complete should automatically be trigger on characters not being
         * valid inside an identifier (for example `.` in JavaScript) list them in
         * `triggerCharacters`.
         */
        $serverCapabilities->completionProvider->triggerCharacters = ['$', '>', ':',"[", "(", ",", " "];
        /**
         * The server does not support documentHighlight-ing
         * Ref: https://github.com/vimeo/psalm/issues/10397
         */
        $serverCapabilities->documentHighlightProvider = false;

        /**
         * Whether code action supports the `data` property which is
         * preserved between a `textDocument/codeAction` and a
         * `codeAction/resolve` request.
         *
         * Support "Code Actions" if we support data
         *
         * @since LSP 3.16.0
         */
        if ($this->clientCapabilities->textDocument->publishDiagnostics->dataSupport ?? false) {
            $serverCapabilities->codeActionProvider = true;
        }

        /**
         * The server provides signature help support.
         */
        $serverCapabilities->signatureHelpProvider = new SignatureHelpOptions(['(', ',']);

        $this->loadBaseline();

        $this->logInfo("Initializing: Complete.");
        $progress->end('initialized');

        /**
         * Information about the server.
         *
         * @since LSP 3.15.0
         */
        $initializeResultServerInfo = new InitializeResultServerInfo('Psalm Language Server', PSALM_VERSION);

        return new InitializeResult(self::omitNullProperties($serverCapabilities), $initializeResultServerInfo);
    }

    /**
     * The initialized notification is sent from the client to the server after the client received the result of the
     * initialize request but before the client is sending any other request or notification to the server.
     * The server can use the initialized notification for example to dynamically register capabilities.
     * The initialized notification may only be sent once.
     */
    public function initialized(): void
    {
        try {
            $this->client->refreshConfiguration();
        } catch (Throwable $e) {
            $this->logError((string) $e);
        }
        $this->clientStatus('running');
    }

    /**
     * Applies the client configuration after its settings changed from $previous. The open files are analyzed again
     * when their diagnostics change.
     */
    public function clientConfigurationChanged(ClientConfiguration $previous): void
    {
        $configuration = $this->client->clientConfiguration;

        if ($configuration->onchangeLineLimit !== $previous->onchangeLineLimit) {
            $this->project_analyzer->onchange_line_limit = $configuration->onchangeLineLimit;
        }

        if ($configuration->baseline !== $previous->baseline) {
            $this->loadBaseline();
        }

        if ($previous->provideDiagnostics && !$configuration->provideDiagnostics) {
            $this->client->textDocument->clearAllDiagnostics();
        } elseif ($this->codebase->file_provider->getOpenFilesPath() !== []
            && $configuration->provideDiagnostics
            && (!$previous->provideDiagnostics
                || $configuration->hideWarnings !== $previous->hideWarnings
                || $configuration->findUnusedVariables !== $previous->findUnusedVariables
                || $configuration->baseline !== $previous->baseline)
        ) {
            // with the changes skipped before
            $this->queueFileAnalysisWithOpenedFiles();
            return;
        }

        if ($configuration->onchangeLineLimit !== $previous->onchangeLineLimit) {
            foreach ($this->skippedChanges as $file_path => $change) {
                $this->changeDocument($file_path, $change['uri'], $change['text'], $change['version']);
            }
        }
    }

    /**
     * Takes the new text of an open document, and queues its analysis unless it is over the on-change line limit
     */
    public function changeDocument(string $file_path, string $uri, string $text, ?int $version): void
    {
        $line_limit = $this->project_analyzer->onchange_line_limit;

        if ($line_limit === 0 || ($line_limit !== null && substr_count($text, "\n") > $line_limit)) {
            $this->skippedChanges[$file_path] = ['uri' => $uri, 'text' => $text, 'version' => $version];
            return;
        }

        unset($this->skippedChanges[$file_path]);
        $this->codebase->addTemporaryFileChanges($file_path, $text, $version);
        $this->queueChangeFileAnalysis($file_path, $uri, $version);
    }

    /**
     * Makes the skipped text of a file the one to analyze, also for an analysis of an older version that is pending
     *
     * @return ?int the version of that text
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function applySkippedChange(string $file_path): ?int
    {
        if (!isset($this->skippedChanges[$file_path])) {
            return null;
        }

        ['text' => $text, 'version' => $version] = $this->skippedChanges[$file_path];
        unset($this->skippedChanges[$file_path]);
        $this->codebase->addTemporaryFileChanges($file_path, $text, $version);

        if (isset($this->pendingAnalysis[$file_path])) {
            $this->pendingAnalysis[$file_path]['version'] = $version;
        }

        return $version;
    }

    /**
     * Reads the baseline of the settings again if the file is that baseline
     *
     * @return bool whether it was
     */
    public function reloadBaselineIfItIs(string $file_path): bool
    {
        $baseline = $this->client->clientConfiguration->baseline;
        if ($baseline === null) {
            return false;
        }

        // the path of a URI is a real path, with the separators of the system
        $baseline = Path::makeAbsolute($baseline, (string) getcwd());
        $real_baseline = realpath($baseline);
        if (Path::canonicalize($real_baseline === false ? $baseline : $real_baseline)
            !== Path::canonicalize($file_path)
        ) {
            return false;
        }

        $this->loadBaseline();

        return true;
    }

    private function loadBaseline(): void
    {
        $baseline = $this->client->clientConfiguration->baseline;
        if ($baseline === null) {
            $this->issue_baseline = [];
            return;
        }

        $this->logInfo('Utilizing Baseline: ' . $baseline);
        $file_provider = new FileProvider;
        // the contents read before are those the file had then
        $file_provider->forgetContents($baseline);
        try {
            $this->issue_baseline = ErrorBaseline::read($file_provider, $baseline);
        } catch (Throwable $e) {
            $this->issue_baseline = [];
            $this->logError('Could not read the baseline ' . $baseline . ': ' . $e->getMessage());
        }
    }

    /**
     * The session that psalm-mcp can ask, before the project is scanned
     */
    private function createSharedSession(): ?Session
    {
        $config = $this->codebase->config;

        if (SharedSession::getPath($config->source_filename) === null || !Snapshot::isSupported()) {
            return null;
        }

        try {
            return Session::createShared(
                $this->project_analyzer,
                $config->error_baseline === null ? [] : ProjectBootstrap::readBaselineFile($config->error_baseline),
                Mcp::getSetupFiles($config, $config->base_dir, CliUtils::getVendorDir($config->base_dir)),
                $config->base_dir,
            );
        } catch (ProjectBootstrapException) {
            return null;
        }
    }

    /**
     * Queue Change File Analysis
     */
    public function queueChangeFileAnalysis(string $file_path, string $uri, ?int $version = null): void
    {
        $this->scheduleAnalysis([$file_path => $uri], $version, $this->client->clientConfiguration->onChangeDebounceMs);
    }

    /**
     * Queue Open File Analysis
     */
    public function queueOpenFileAnalysis(string $file_path, string $uri, ?int $version = null): void
    {
        $this->scheduleAnalysis([$file_path => $uri], $version, $this->client->clientConfiguration->onOpenDebounceMs);
    }

    /**
     * Queue Saved File Analysis
     */
    public function queueSaveFileAnalysis(string $file_path, string $uri): void
    {
        // the saved text may be newer than the version of a pending change, e.g. after a change over the line limit
        $this->cancelPendingAnalysis($file_path);
        $this->queueFileAnalysisWithOpenedFiles([$file_path => $uri]);
    }

    /**
     * Queue File Analysis appending any opened files
     *
     * This allows for reanalysis of files that have been opened
     *
     * @param array<string, string> $files
     */
    public function queueFileAnalysisWithOpenedFiles(array $files = []): void
    {
        /** @var array<string, string> $opened */
        $opened = array_reduce(
            $this->project_analyzer->getCodebase()->file_provider->getOpenFilesPath(),
            function (array $opened, string $file_path) {
                $opened[$file_path] = $this->pathToUri($file_path);
                return $opened;
            },
            $files,
        );

        foreach ($this->skippedChanges as $file_path => ['uri' => $uri]) {
            $this->addPendingAnalysis([$file_path => $uri], $this->applySkippedChange($file_path));
        }

        $this->doVersionedAnalysis($opened);
    }

    /**
     * Drops a file from the pending analysis and from the one that runs, so that a file closed before its analysis
     * ends gets no diagnostics after the client cleared them. A change of it that was skipped is outdated too.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function cancelPendingAnalysis(string $file_path): void
    {
        unset(
            $this->pendingAnalysis[$file_path],
            $this->analyzedFiles[$file_path],
            $this->skippedChanges[$file_path],
        );
    }

    /**
     * Analyzes a file that waits for a debounced analysis right away, so that a request about it reads the analysis of
     * its current contents. The other pending files keep their deadlines.
     */
    public function analyzePendingFile(string $file_path): void
    {
        if (!isset($this->pendingAnalysis[$file_path])) {
            if (isset($this->analyzedFiles[$file_path])) {
                $this->analysis_mutex->acquire()->release();
            }

            return;
        }

        $this->pendingAnalysis[$file_path]['deadline'] = 0.0;
        $this->analyzePendingFiles();
    }

    /**
     * Runs a request about a file on the analysis of its current contents. A file that is not open in the editor is
     * analyzed for the request, without diagnostics, and its analysis is forgotten when the request ends.
     *
     * @template T
     * @param Closure(): T $request
     * @return T
     */
    public function withAnalysisOf(string $file_path, Closure $request): mixed
    {
        $requested = isset($this->requestedFiles[$file_path]);
        $this->requestedFiles[$file_path] = ($this->requestedFiles[$file_path] ?? 0) + 1;

        try {
            if (!$requested
                && !isset($this->pendingAnalysis[$file_path])
                && !isset($this->codebase->file_provider->getOpenFilesPath()[$file_path])
                && $this->codebase->file_provider->fileExists($file_path)
            ) {
                $lock = $this->analysis_mutex->acquire();

                try {
                    $this->analyze([$file_path => $this->pathToUri($file_path)], [], false, false);
                } finally {
                    $lock->release();
                }
            } else {
                $this->analyzePendingFile($file_path);
            }

            return $request();
        } finally {
            if (--$this->requestedFiles[$file_path] === 0) {
                unset($this->requestedFiles[$file_path]);
                $this->forgetAnalysisOfClosedFiles([$file_path => true]);
            }
        }
    }

    /**
     * Forgets the analysis of a file the editor closed, after the running analysis, which would merge it back
     */
    public function forgetAnalysisOfClosedFile(string $file_path): void
    {
        $lock = $this->analysis_mutex->acquire();

        try {
            $this->codebase->analyzer->forgetAnalysisOfFile($this->codebase->file_reference_provider, $file_path);
        } finally {
            $lock->release();
        }
    }

    /**
     * Forgets the analysis of the files that are neither open in the editor nor read by a running request: the editor
     * asks only about its open files, and one it opens again is analyzed in full
     *
     * @param array<string, mixed> $files
     */
    private function forgetAnalysisOfClosedFiles(array $files): void
    {
        $open_files = $this->codebase->file_provider->getOpenFilesPath();
        foreach ($files as $file_path => $_) {
            if (!isset($open_files[$file_path]) && !isset($this->requestedFiles[$file_path])) {
                $this->codebase->analyzer->forgetAnalysisOfFile($this->codebase->file_reference_provider, $file_path);
            }
        }
    }

    /**
     * Adds the files to the pending analysis, due after the debounce of this event. One analysis runs at a time: the
     * events that arrive meanwhile only update the pending files, and each file is analyzed once, at its latest
     * version. Each event only moves the deadline of its own files.
     *
     * @param array<string, string> $files
     */
    private function scheduleAnalysis(array $files, ?int $version, ?int $debounce_ms): void
    {
        $this->addPendingAnalysis($files, $version, ($debounce_ms ?? 0) / 1000);

        if ($debounce_ms === null) {
            $this->analyzePendingFiles();
        } else {
            $this->armPendingAnalysisTimer();
        }
    }

    /**
     * @param array<string, string> $files
     * @psalm-capabilities read-props|write-this-props|write-refs|time
     */
    private function addPendingAnalysis(array $files, ?int $version, float $delay = 0.0): void
    {
        $deadline = self::now() + $delay;
        foreach ($files as $file_path => $uri) {
            $this->pendingAnalysis[$file_path] = [
                'uri' => $uri,
                'version' => $version ?? $this->pendingAnalysis[$file_path]['version'] ?? null,
                'deadline' => $deadline,
            ];
        }
    }

    private function armPendingAnalysisTimer(): void
    {
        EventLoop::cancel($this->pendingAnalysisToken);
        if ($this->pendingAnalysis === []) {
            return;
        }

        $deadline = min(array_column($this->pendingAnalysis, 'deadline'));
        /** @psalm-suppress MixedAssignment,UnusedPsalmSuppress */
        $this->pendingAnalysisToken = EventLoop::delay(
            max(0.0, $deadline - self::now()),
            $this->analyzePendingFiles(...),
        );
    }

    /**
     * Queue File Analysis with optional version, together with the pending files that are due
     *
     * @param array<string, string> $files
     */
    public function doVersionedAnalysis(array $files, ?int $version = null): void
    {
        $this->addPendingAnalysis($files, $version);
        $this->analyzePendingFiles();
    }

    /**
     * @psalm-capabilities time
     */
    private static function now(): float
    {
        return (float) hrtime(true) / 1e9;
    }

    /**
     * Analyzes the pending files whose deadline has passed, and arms the timer for the others
     */
    private function analyzePendingFiles(): void
    {
        $lock = $this->analysis_mutex->acquire();

        try {
            $now = self::now();
            $pending = array_filter($this->pendingAnalysis, static fn(array $file): bool => $file['deadline'] <= $now);
            $this->pendingAnalysis = array_diff_key($this->pendingAnalysis, $pending);
            $this->armPendingAnalysisTimer();

            if ($pending !== []) {
                $this->analyze(
                    array_map(static fn(array $file): string => $file['uri'], $pending),
                    array_map(static fn(array $file): ?int => $file['version'], $pending),
                    false,
                );
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Analyzes a file and the files that depend on it, also if it did not change
     */
    public function analyzeAgain(string $file_path, string $uri): void
    {
        $lock = $this->analysis_mutex->acquire();

        try {
            $this->analyze([$file_path => $uri], [$file_path => $this->applySkippedChange($file_path)], true);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array<string, string> $files
     * @param array<string, ?int> $versions
     */
    private function analyze(array $files, array $versions, bool $force, bool $publish = true): void
    {
        $this->analyzedFiles = $files;
        $file_reference_provider = $this->codebase->file_reference_provider;
        $files_with_analysis = $this->codebase->analyzer->getFilesWithAnalysis($file_reference_provider);

        try {
            $this->logDebug('Doing Analysis', ['versions' => $versions]);
            $this->applyFindUnusedVariables();
            $this->codebase->reloadFiles(
                $this->project_analyzer,
                array_keys($files),
                $force,
            );

            $this->codebase->analyzer->addFilesToAnalyze(
                array_combine(array_keys($files), array_keys($files)),
            );

            $this->logDebug("Reloading Files");
            $this->codebase->analyzer->analyzeFiles(
                $this->project_analyzer,
                1,
                false,
                in_copy: EventLoop::getDriver()->isRunning(),
            );

            if ($publish) {
                // without those of a file that was closed or saved meanwhile
                $this->emitVersionedIssues($this->analyzedFiles, $versions);
            } else {
                IssueBuffer::clear();
            }
        } catch (Throwable $e) {
            $this->logError((string) $e);
        } finally {
            // also the files that the analyzed ones include
            $this->forgetAnalysisOfClosedFiles(
                $files + array_diff_key(
                    $this->codebase->analyzer->getFilesWithAnalysis($file_reference_provider),
                    $files_with_analysis,
                ),
            );
            $this->analyzedFiles = [];
            // the pages of the small values that the analysis freed, see initialize()
            gc_mem_caches();
        }
    }

    /**
     * Applies the findUnusedVariables setting, between two analyses: one that runs while the setting changes records
     * the methods it analyzed under the previous value when it ends. The first value drops the cached results even
     * when the codebase has it already, as the run that wrote the reference cache may have had another.
     */
    private function applyFindUnusedVariables(): void
    {
        $find_unused_variables = $this->client->clientConfiguration->findUnusedVariables;
        if ($find_unused_variables === null || $find_unused_variables === $this->appliedFindUnusedVariables) {
            return;
        }

        $this->appliedFindUnusedVariables = $find_unused_variables;

        if ($find_unused_variables) {
            $this->codebase->reportUnusedVariables();
        } else {
            $this->codebase->find_unused_variables = false;
        }

        // the issues of the methods that are not analyzed again are replayed from before the change
        $this->codebase->file_reference_provider->setAnalyzedMethods([]);
    }

    /**
     * Emit Publish Diagnostics
     *
     * @param array<string, string> $files
     * @param array<string, ?int> $versions the document version of each file, if known
     */
    public function emitVersionedIssues(array $files, array $versions = []): void
    {
        $this->logDebug("Perform Analysis", [
            'files' => array_keys($files),
            'versions' => $versions,
        ]);

        //Copy variable here to be able to process it
        $issue_baseline = $this->issue_baseline;

        $data = IssueBuffer::clear();
        $config = $this->project_analyzer->getCodebase()->config;
        foreach ($files as $file_path => $uri) {
            //Dont report errors in files we are not watching
            if (!$config->isInProjectDirs($file_path)) {
                continue;
            }
            $diagnostics = array_map(
                function (IssueData $issue_data): Diagnostic {
                    //$check_name = $issue->check_name;
                    $description = '[' . $issue_data->type . '] ' . $issue_data->message;
                    $severity = $issue_data->severity;

                    $start_line = max($issue_data->line_from, 1);
                    $end_line = $issue_data->line_to;
                    $start_column = $issue_data->column_from;
                    $end_column = $issue_data->column_to;
                    // Language server has 0 based lines and columns, phan has 1-based lines and columns.
                    $range = new Range(
                        new Position($start_line - 1, $start_column - 1),
                        new Position($end_line - 1, $end_column - 1),
                    );
                    $diagnostic_severity = match ($severity) {
                        IssueData::SEVERITY_INFO => DiagnosticSeverity::WARNING,
                        default => DiagnosticSeverity::ERROR,
                    };
                    $diagnostic = new Diagnostic(
                        $description,
                        $range,
                        null,
                        $diagnostic_severity,
                        'psalm',
                    );

                    $diagnostic->data = [
                        'type' => $issue_data->type,
                        'snippet' => $issue_data->snippet,
                        'line_from' => $issue_data->line_from,
                        'line_to' => $issue_data->line_to,
                    ];

                    $diagnostic->code = $issue_data->shortcode;

                    /**
                     * Client supports a codeDescription property
                     *
                     * @since LSP 3.16.0
                     */
                    if ($this->clientCapabilities->textDocument->publishDiagnostics->codeDescriptionSupport ?? false) {
                        $diagnostic->codeDescription = new CodeDescription($issue_data->link);
                    }

                    return self::omitNullProperties($diagnostic);
                },
                array_filter(
                    array_map(static function (IssueData $issue_data) use (&$issue_baseline, $config): IssueData {
                        if (BaselineMatcher::consume(
                            $config,
                            $issue_baseline,
                            $issue_data->file_name,
                            $issue_data->type,
                            $issue_data->selected_text,
                        )) {
                            // the issues of the methods that are not analyzed again are those the cache holds
                            $issue_data = clone $issue_data;
                            $issue_data->severity = IssueData::SEVERITY_INFO;
                        }

                        return $issue_data;
                    }, $data[$file_path] ?? []),
                    function (IssueData $issue_data) {
                        //Hide Warnings
                        if ($issue_data->severity === IssueData::SEVERITY_INFO &&
                            $this->client->clientConfiguration->hideWarnings
                        ) {
                            return false;
                        }

                        return true;
                    },
                ),
            );

            $this->client->textDocument->publishDiagnostics(
                $uri,
                array_values($diagnostics),
                $versions[$file_path] ?? null,
            );
        }
    }

    /**
     * The LSP types declare their optional fields as untyped properties, which PHP initializes to null, and a null
     * is not an absent field: strict clients refuse it. Dropping them leaves what was set.
     *
     * @template T of object
     * @param T $object
     * @return T
     * @psalm-capabilities read-props|write-props
     */
    private static function omitNullProperties(object $object): object
    {
        /** @var mixed $value */
        foreach (get_object_vars($object) as $name => $value) {
            if ($value === null) {
                unset($object->$name);
            } elseif (is_object($value)) {
                $object->$name = self::omitNullProperties($value);
            }
        }

        return $object;
    }

    /**
     * The client cancels a request it no longer needs. Requests are answered synchronously, in the order they arrive,
     * so the request was already answered when its cancellation is read.
     *
     * @psalm-capabilities read-props
     */
    public function cancelRequest(): void
    {
    }

    /**
     * The shutdown request is sent from the client to the server. It asks the server to shut down, but to not exit
     * (otherwise the response might not be delivered correctly to the client). There is a separate exit notification
     * that asks the server to exit. Clients must not send any notifications other than exit or requests to a server to
     * which they have sent a shutdown request. Clients should also wait with sending the exit notification until they
     * have received a response from the shutdown request.
     */
    public function shutdown(): void
    {
        $this->clientStatus('closing');
        $this->logInfo("Shutting down...");
        $this->clientStatus('closed');
    }

    /**
     * A notification to ask the server to exit its process.
     * The server should exit with success code 0 if the shutdown request has been received before;
     * otherwise with error code 1.
     */
    public function exit(): never
    {
        $this->shared_session?->close();
        exit(0);
    }


    /**
     * Send log message to the client
     *
     * @psalm-param 1|2|3|4 $type
     * @param int $type The log type:
     *  - 1 = Error
     *  - 2 = Warning
     *  - 3 = Info
     *  - 4 = Log
     * @see MessageType
     * @param string  $message The log message to send to the client.
     * @param mixed[] $context The log context
     */
    public function log(int $type, string $message, array $context = []): void
    {
        $logLevel = $this->client->clientConfiguration->logLevel;
        if ($logLevel === null) {
            return;
        }

        if ($type > $logLevel) {
            return;
        }

        if (!empty($context)) {
            $message .= "\n" . (string) json_encode($context, JSON_PRETTY_PRINT);
        }
        try {
            $this->client->logMessage(
                new LogMessage(
                    $type,
                    $message,
                ),
            );
        } catch (Throwable) {
            // do nothing as we could potentially go into a loop here is not careful
            //TODO: Investigate if we can use error_log instead
        }
    }

    /**
     * Log Throwable Error
     */
    public function logThrowable(Throwable $throwable): void
    {
        $this->log(MessageType::ERROR, (string) $throwable);
    }

    /**
     * Log Error message to the client
     */
    public function logError(string $message, array $context = []): void
    {
        $this->log(MessageType::ERROR, $message, $context);
    }

    /**
     * Log Info message to the client
     */
    public function logInfo(string $message, array $context = []): void
    {
        $this->log(MessageType::INFO, $message, $context);
    }

    /**
     * Log Debug message to the client
     */
    public function logDebug(string $message, array $context = []): void
    {
        $this->log(MessageType::LOG, $message, $context);
    }

    /**
     * Send status message to client. This is the same as sending a log message,
     * except this is meant for parsing by the client to present status updates in a UI.
     *
     * @param string $status The log message to send to the client. Should not contain colons `:`.
     * @param string|null $additional_info This is additional info that the client
     *                                       can use as part of the display message.
     */
    private function clientStatus(string $status, ?string $additional_info = null): void
    {
        try {
            $this->client->event(
                new LogMessage(
                    MessageType::INFO,
                    $status . (!empty($additional_info) ? ': ' . $additional_info : ''),
                ),
            );
        } catch (Throwable) {
            // do nothing
        }
    }

    /**
     * Transforms an absolute file path into a URI as used by the language server protocol.
     */
    public function pathToUri(string $filepath): string
    {
        $filepath = str_replace('\\', '/', $filepath);

        $filepath = $this->path_mapper->mapServerToClient($oldpath = $filepath);
        $this->logDebug('Translated path to URI', ['from' => $oldpath, 'to' => $filepath]);

        $filepath = trim($filepath, '/');
        $parts = explode('/', $filepath);
        // Don't %-encode the colon after a Windows drive letter
        $first = array_shift($parts);
        if (!str_ends_with($first, ':')) {
            $first = rawurlencode($first);
        }
        $parts = array_map('rawurlencode', $parts);
        array_unshift($parts, $first);
        $filepath = implode('/', $parts);

        return 'file:///' . $filepath;
    }

    /**
     * Whether the URI names a file (`file://`), rather than e.g. an unsaved `untitled:` document
     *
     * @psalm-pure
     */
    public static function isFileUri(string $uri): bool
    {
        $fragments = parse_url($uri);

        return $fragments !== false
            && ($fragments['scheme'] ?? null) === 'file'
            && isset($fragments['path']);
    }

    /**
     * Transforms URI into file path
     */
    public function uriToPath(string $uri): string
    {
        $filepath = urldecode($this->getPathPart($uri));

        if (str_contains($filepath, ':')) {
            if ($filepath[0] === '/') {
                $filepath = substr($filepath, 1);
            }
            $filepath = str_replace('/', '\\', $filepath);
        }

        $filepath = $this->path_mapper->mapClientToServer($oldpath = $filepath);
        $this->logDebug('Translated URI to path', ['from' => $oldpath, 'to' => $filepath]);

        $realpath = realpath($filepath);
        if ($realpath !== false) {
            return $realpath;
        }

        return $filepath;
    }

    /**
     * @psalm-pure
     */
    private function getPathPart(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH);
        if (!self::isFileUri($uri) || !is_string($path)) {
            throw new InvalidArgumentException("Not a valid file URI: $uri");
        }
        return $path;
    }

    // the methods below forward special paths
    // like `$/cancelRequest` to `$this->cancelRequest()`
    // and `$/a/b/c` to `$this->a->b->c()`

    /**
     * @psalm-pure
     */
    public function __isset(string $prop_name): bool
    {
        return $prop_name === '$';
    }

    /**
     * @return static
     * @psalm-mutation-free
     */
    public function __get(string $_prop_name): self
    {
        return $this;
    }
}
