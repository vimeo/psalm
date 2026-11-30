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
use Psalm\Internal\Composer;
use Psalm\Internal\LanguageServer\Provider\InMemoryProjectCacheProvider;
use Psalm\Internal\LanguageServer\Server\TextDocument as ServerTextDocument;
use Psalm\Internal\LanguageServer\Server\Workspace as ServerWorkspace;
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
use Throwable;

use function array_combine;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_reduce;
use function array_shift;
use function array_unshift;
use function array_values;
use function cli_set_process_title;
use function explode;
use function fwrite;
use function get_object_vars;
use function implode;
use function is_object;
use function is_string;
use function json_encode;
use function max;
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
use function trim;
use function uniqid;
use function urldecode;

use const ARRAY_FILTER_USE_KEY;
use const JSON_PRETTY_PRINT;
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
     * The AMP Delay token
     */
    private string $versionedAnalysisDelayToken = '';

    /**
     * The version of each document the client opened, as of its last didOpen or didChange
     *
     * @var array<string, int>
     */
    private array $document_versions = [];

    /**
     * The files whose diagnostics the client last received are not empty
     *
     * @var array<string, true>
     */
    private array $files_with_diagnostics = [];

    /**
     * The open files replaced on disk without being analysed, which the codebase forgets once they are closed
     *
     * @var array<string, true>
     */
    private array $files_replaced_while_open = [];

    /** @var array<string,array<string,array{o:int, s: list<string>}>> */
    private array $issue_baseline = [];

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
                if (!$msg->body) {
                    return;
                }

                // Ignore responses, this is the handler for requests and notifications
                if (Response::isResponse($msg->body)) {
                    return;
                }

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

    /**
     * Start the Server
     */
    public static function run(
        Config $config,
        ClientConfiguration $clientConfiguration,
        string $base_dir,
        PathMapper $path_mapper,
        bool $inMemory = false,
    ): void {
        $progress = new Progress();

        if ($inMemory) {
            $providers = new Providers(
                new FileProvider,
                new ParserCacheProvider($config, Composer::getLockFile($base_dir), CacheMode::Memory),
                new FileStorageCacheProvider($config, Composer::getLockFile($base_dir), CacheMode::Memory),
                new ClassLikeStorageCacheProvider($config, Composer::getLockFile($base_dir), CacheMode::Memory),
                new FileReferenceCacheProvider($config, Composer::getLockFile($base_dir), CacheMode::Memory),
                new InMemoryProjectCacheProvider,
            );
        } else {
            $providers = new Providers(
                new FileProvider,
                new ParserCacheProvider($config, Composer::getLockFile($base_dir)),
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
            1,
            $progress,
            $codebase,
        );

        if ($clientConfiguration->onchangeLineLimit) {
            $project_analyzer->onchange_line_limit = $clientConfiguration->onchangeLineLimit;
        }

        //Setup Project Analyzer
        $project_analyzer->provide_completion = (bool) $clientConfiguration->provideCompletion;

        @cli_set_process_title('Psalm ' . PSALM_VERSION . ' - PHP Language Server');

        if (!$clientConfiguration->TCPServerMode && $clientConfiguration->TCPServerAddress) {
            // Connect to a TCP server
            $socket = stream_socket_client('tcp://' . $clientConfiguration->TCPServerAddress, $errno, $errstr);
            if ($socket === false) {
                fwrite(STDERR, "Could not connect to language client. Error $errno\n$errstr");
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
            $tcpServer = stream_socket_server('tcp://' . $clientConfiguration->TCPServerAddress, $errno, $errstr);
            if ($tcpServer === false) {
                fwrite(STDERR, "Could not listen on {$clientConfiguration->TCPServerAddress}. Error $errno\n$errstr");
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
     * @psalm-return InitializeResult
     */
    public function initialize(
        ClientCapabilities $capabilities,
        ?ClientInfo $clientInfo = null,
        ?string $rootUri = null,
        ?string $trace = null,
        ?string $workDoneToken = null,
    ): InitializeResult {
        $this->clientInfo = $clientInfo;
        $this->clientCapabilities = $capabilities;
        $this->trace = $trace;

        if ($rootUri !== null) {
            $this->path_mapper->configureClientRoot($this->getPathPart($rootUri));
        }

        $progress = $this->client->makeProgress($workDoneToken ?? uniqid('tkn', true));

        $this->logInfo("Initializing...");
        $progress->begin('Psalm', 'initializing');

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

        if ($this->textDocument === null) {
            $this->textDocument = new ServerTextDocument(
                $this,
                $this->codebase,
                $this->project_analyzer,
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
        if ($this->project_analyzer->onchange_line_limit === 0) {
            /**
             * Documents should not be synced at all.
             */
            $textDocumentSyncOptions->change = TextDocumentSyncKind::NONE;
        } else {
            /**
             * Documents are synced by always sending the full content
             * of the document.
             */
            $textDocumentSyncOptions->change = TextDocumentSyncKind::FULL;
        }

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
        $serverCapabilities->documentSymbolProvider = false;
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
         */
        if ($this->project_analyzer->provide_completion) {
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
        }
                /**
                 * The server provides document symbol support.
                 * Support "Find all symbols"
                 */
                $serverCapabilities->documentSymbolProvider = false;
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

        if ($this->client->clientConfiguration->baseline !== null) {
            $this->logInfo('Utilizing Baseline: '.$this->client->clientConfiguration->baseline);
            $this->issue_baseline= ErrorBaseline::read(
                new FileProvider,
                $this->client->clientConfiguration->baseline,
            );
        }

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
     * Queue Change File Analysis
     */
    public function queueChangeFileAnalysis(string $file_path, string $uri, ?int $version = null): void
    {
        $this->trackDocumentVersion($file_path, $version);
        $this->doVersionedAnalysisOnChangeDebounce([$file_path => $uri], $version);
    }

    /**
     * Queue Open File Analysis
     */
    public function queueOpenFileAnalysis(string $file_path, string $uri, ?int $version = null): void
    {
        $this->trackDocumentVersion($file_path, $version);
        $this->doVersionedAnalysisOnOpenDebounce([$file_path => $uri], $version);
    }

    /**
     * Records the version of an open document the client sent, whether or not it is analysed
     *
     * @psalm-external-mutation-free
     */
    public function trackDocumentVersion(string $file_path, ?int $version): void
    {
        if ($version !== null) {
            $this->document_versions[$file_path] = $version;
        }
    }

    /**
     * Queue Closed File Analysis
     */
    public function queueClosedFileAnalysis(string $file_path, string $uri): void
    {
        // a file changed on disk doesn't replace the pending analysis of an edited document
        $this->analyzeAndEmit([$file_path => $uri]);
    }

    /**
     * Reloads the codebase without files deleted from disk, and clears the diagnostics published for them
     *
     * @param array<string, string> $files
     */
    public function queueDeletedFilesAnalysis(array $files): void
    {
        $this->analyzeAndEmit($files, null, array_intersect_key($files, $this->files_with_diagnostics));
    }

    /**
     * Has the codebase forget the file once its document is closed: the file was replaced on disk while open
     *
     * @psalm-external-mutation-free
     */
    public function invalidateOnClose(string $file_path): void
    {
        $this->files_replaced_while_open[$file_path] = true;
    }

    /**
     * Clears the diagnostics of a closed document if the client has any, and forgets a file replaced while open
     */
    public function closeDocument(string $file_path, string $uri): void
    {
        if (isset($this->files_replaced_while_open[$file_path])) {
            unset($this->files_replaced_while_open[$file_path]);
            $this->codebase->invalidateInformationForFile($file_path);
        }

        if (isset($this->files_with_diagnostics[$file_path])
            && $this->client->textDocument->publishDiagnostics($uri, [])
        ) {
            unset($this->files_with_diagnostics[$file_path]);
        }
    }

    /**
     * @param array<string, string> $files
     * @return array<string, string> those the client sent no other version of since $version
     * @psalm-capabilities read-props
     */
    private function withoutNewerVersions(array $files, ?int $version): array
    {
        if ($version === null) {
            return $files;
        }

        return array_filter(
            $files,
            fn(string $file_path): bool => ($this->document_versions[$file_path] ?? $version) === $version,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Queue Saved File Analysis
     */
    public function queueSaveFileAnalysis(string $file_path, string $uri): void
    {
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

        $this->doVersionedAnalysis($opened);
    }

    /**
     * Debounced Queue File Analysis with optional version for onChange events
     *
     * @param array<string, string> $files
     */
    public function doVersionedAnalysisOnChangeDebounce(array $files, ?int $version = null): void
    {
        EventLoop::cancel($this->versionedAnalysisDelayToken);
        if ($this->client->clientConfiguration->onChangeDebounceMs === null) {
            $this->doVersionedAnalysis($files, $version);
        } else {
            /** @psalm-suppress MixedAssignment,UnusedPsalmSuppress */
            $this->versionedAnalysisDelayToken = EventLoop::delay(
                $this->client->clientConfiguration->onChangeDebounceMs / 1000,
                function () use ($files, $version): void {
                    // a later change, analysed or not, replaced the contents of this version
                    $files = $this->withoutNewerVersions($files, $version);

                    if ($files) {
                        $this->doVersionedAnalysis($files, $version);
                    }
                },
            );
        }
    }

    /**
     * Debounced Queue File Analysis with optional version for onOpen events
     *
     * @param array<string, string> $files
     */
    public function doVersionedAnalysisOnOpenDebounce(array $files, ?int $version = null): void
    {
        if ($this->client->clientConfiguration->onOpenDebounceMs === null) {
            $this->doVersionedAnalysis($files, $version);
        } else {
            EventLoop::delay(
                $this->client->clientConfiguration->onOpenDebounceMs / 1000,
                function () use ($files, $version): void {
                    $files = array_filter(
                        $this->withoutNewerVersions($files, $version),
                        fn(string $file_path) => $this->project_analyzer->getCodebase()->file_provider
                        ->isOpen($file_path),
                        ARRAY_FILTER_USE_KEY,
                    );
                    $this->doVersionedAnalysis($files, $version);
                },
            );
        }
    }

    /**
     * Queue File Analysis with optional version
     *
     * @param array<string, string> $files
     */
    public function doVersionedAnalysis(array $files, ?int $version = null): void
    {
        EventLoop::cancel($this->versionedAnalysisDelayToken);
        $this->analyzeAndEmit($files, $version);
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string>|null $files_to_publish the files of $files to publish issues for, all if null
     */
    private function analyzeAndEmit(array $files, ?int $version = null, ?array $files_to_publish = null): void
    {
        try {
            $this->logDebug("Doing Analysis from version: $version");
            $this->codebase->reloadFiles(
                $this->project_analyzer,
                array_keys($files),
            );

            $this->codebase->analyzer->addFilesToAnalyze(
                array_combine(array_keys($files), array_keys($files)),
            );

            $this->logDebug("Reloading Files");
            $this->codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

            $this->emitVersionedIssues($files_to_publish ?? $files, $version);
        } catch (Throwable $e) {
            $this->logError((string) $e);
        }
    }

    /**
     * Emit Publish Diagnostics
     *
     * Also publishes the other open documents the reload queued for analysis. A document gets $version if it is one
     * of $files, and otherwise the version the client last sent for it.
     *
     * @param array<string, string> $files
     */
    public function emitVersionedIssues(array $files, ?int $version = null): void
    {
        $versions = $version === null ? [] : array_fill_keys(array_keys($files), $version);
        $open_files = $this->codebase->file_provider->getOpenFilesPath();

        foreach ($this->codebase->analyzer->getFilesToAnalyze() as $file_path => $_) {
            if (!isset($files[$file_path]) && isset($open_files[$file_path])) {
                $files[$file_path] = $this->pathToUri($file_path);
            }
        }

        $this->logDebug("Perform Analysis", [
            'files' => array_keys($files),
            'version' => $version,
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

            if (!$this->client->textDocument->publishDiagnostics(
                $uri,
                array_values($diagnostics),
                $versions[$file_path]
                    ?? (isset($open_files[$file_path]) ? $this->document_versions[$file_path] ?? null : null),
            )) {
                continue;
            }

            if ($diagnostics) {
                $this->files_with_diagnostics[$file_path] = true;
            } else {
                unset($this->files_with_diagnostics[$file_path]);
            }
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
        $codebase = $this->project_analyzer->getCodebase();
        $scanned_files = $codebase->scanner->getScannedFiles();
        $codebase->file_reference_provider->updateReferenceCache(
            $codebase,
            $scanned_files,
        );
        $this->clientStatus('closed');
    }

    /**
     * A notification to ask the server to exit its process.
     * The server should exit with success code 0 if the shutdown request has been received before;
     * otherwise with error code 1.
     *
     * @psalm-pure
     */
    public function exit(): never
    {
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
     * Log Warning message to the client
     */
    public function logWarning(string $message, array $context = []): void
    {
        $this->log(MessageType::WARNING, $message, $context);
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
