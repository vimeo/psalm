<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer;

use LanguageServerProtocol\LogMessage;
use LanguageServerProtocol\LogTrace;
use Psalm\Internal\LanguageServer\Client\Progress\LegacyProgress;
use Psalm\Internal\LanguageServer\Client\Progress\Progress;
use Psalm\Internal\LanguageServer\Client\Progress\ProgressInterface;
use Psalm\Internal\LanguageServer\Client\TextDocument as ClientTextDocument;
use Psalm\Internal\LanguageServer\Client\Workspace as ClientWorkspace;
use Revolt\EventLoop;
use Throwable;

use function filter_var;
use function is_array;
use function is_null;
use function is_numeric;
use function is_object;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;

use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOLEAN;
use const JSON_THROW_ON_ERROR;

/**
 * @internal
 */
final class LanguageClient
{
    /**
     * Handles textDocument/* methods
     */
    public ClientTextDocument $textDocument;

    /**
     * Handles workspace/* methods
     */
    public ClientWorkspace $workspace;

    /**
     * The client handler
     */
    private readonly ClientHandler $handler;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        ProtocolReader $reader,
        ProtocolWriter $writer,
        /**
         * The Language Server
         */
        private readonly LanguageServer $server,
        /**
         * The Client Configuration
         */
        public ClientConfiguration $clientConfiguration,
    ) {
        $this->handler = new ClientHandler($reader, $writer);

        $this->textDocument = new ClientTextDocument($this->handler, $this->server);
        $this->workspace = new ClientWorkspace($this->handler, $this->server);
    }

    /**
     * Request Configuration from Client and save it
     */
    public function refreshConfiguration(): void
    {
        $capabilities = $this->server->clientCapabilities;
        if ($capabilities->workspace->configuration ?? false) {
            EventLoop::queue(function (): void {
                try {
                    /** @var mixed $config */
                    [$config] = $this->workspace->requestConfiguration('psalm');
                    $this->applySettings($config);
                } catch (Throwable $e) {
                    $this->server->logError('There was an error getting configuration: ' . $e->getMessage());
                }
            });
        }
    }

    /**
     * A notification to log the trace of the server’s execution.
     * The amount and content of these notifications depends on the current trace configuration.
     *
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function logTrace(LogTrace $logTrace): void
    {
        //If trace is 'off', the server should not send any logTrace notification.
        if (is_null($this->server->trace) || $this->server->trace === 'off') {
            return;
        }

        //If trace is 'messages', the server should not add the 'verbose' field in the LogTraceParams.
        if ($this->server->trace === 'messages') {
            $logTrace->verbose = null;
        }

        $this->handler->notify(
            '$/logTrace',
            $logTrace,
        );
    }

    /**
     * Send a log message to the client.
     */
    public function logMessage(LogMessage $logMessage): void
    {
        $this->handler->notify(
            'window/logMessage',
            $logMessage,
        );
    }

    /**
     * The telemetry notification is sent from the
     * server to the client to ask the client to log
     * a telemetry event.
     *
     * The protocol doesn’t specify the payload since no
     * interpretation of the data happens in the protocol.
     * Most clients even don’t handle the event directly
     * but forward them to the extensions owing the corresponding
     * server issuing the event.
     */
    public function event(LogMessage $logMessage): void
    {
        $this->handler->notify(
            'telemetry/event',
            $logMessage,
        );
    }

    /**
     * @psalm-mutation-free
     */
    public function makeProgress(string $token): ProgressInterface
    {
        if ($this->server->clientCapabilities->window->workDoneProgress ?? false) {
            return new Progress($this->handler, $token);
        }

        return new LegacyProgress($this->handler);
    }

    /**
     * Applies the settings of the psalm section of the client configuration. A setting the client leaves out keeps
     * its value.
     */
    public function applySettings(mixed $settings): void
    {
        if (!is_array($settings) && !is_object($settings)) {
            return;
        }

        /** @var mixed */
        $array = json_decode(json_encode($settings, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($array) || $array === []) {
            return;
        }

        $previous = clone $this->clientConfiguration;
        $configuration = $this->clientConfiguration;

        $configuration->hideWarnings = self::bool($array, 'hideWarnings') ?? $configuration->hideWarnings;
        $configuration->provideCompletion = self::bool($array, 'provideCompletion')
            ?? $configuration->provideCompletion;
        $configuration->provideDefinition = self::bool($array, 'provideDefinition')
            ?? $configuration->provideDefinition;
        $configuration->provideHover = self::bool($array, 'provideHover') ?? $configuration->provideHover;
        $configuration->provideSignatureHelp = self::bool($array, 'provideSignatureHelp')
            ?? $configuration->provideSignatureHelp;
        $configuration->provideDocumentSymbols = self::bool($array, 'provideDocumentSymbols')
            ?? $configuration->provideDocumentSymbols;
        $configuration->provideCodeActions = self::bool($array, 'provideCodeActions')
            ?? $configuration->provideCodeActions;
        $configuration->provideDiagnostics = self::bool($array, 'provideDiagnostics')
            ?? $configuration->provideDiagnostics;
        $configuration->findUnusedVariables = self::bool($array, 'findUnusedVariables')
            ?? $configuration->findUnusedVariables;
        $configuration->onChangeDebounceMs = self::int($array, 'onChangeDebounceMs')
            ?? $configuration->onChangeDebounceMs;
        $configuration->onOpenDebounceMs = self::int($array, 'onOpenDebounceMs') ?? $configuration->onOpenDebounceMs;
        $configuration->onchangeLineLimit = self::int($array, 'onchangeLineLimit')
            ?? $configuration->onchangeLineLimit;
        $configuration->logLevel = self::int($array, 'logLevel') ?? $configuration->logLevel;
        if (isset($array['baseline']) && is_string($array['baseline'])) {
            $configuration->baseline = $array['baseline'] === '' ? null : $array['baseline'];
        }

        $this->server->clientConfigurationChanged($previous);
    }

    /**
     * @psalm-pure
     */
    private static function bool(array $array, string $key): ?bool
    {
        // a quoted "false" is false
        return isset($array[$key]) && is_scalar($array[$key])
            ? filter_var($array[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;
    }

    /**
     * @psalm-pure
     */
    private static function int(array $array, string $key): ?int
    {
        return isset($array[$key]) && is_numeric($array[$key]) ? (int) $array[$key] : null;
    }
}
