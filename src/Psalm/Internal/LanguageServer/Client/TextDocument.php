<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer\Client;

use LanguageServerProtocol\Diagnostic;
use Psalm\Internal\LanguageServer\ClientHandler;
use Psalm\Internal\LanguageServer\LanguageServer;

/**
 * Provides method handlers for all textDocument/* methods
 *
 * @internal
 */
final class TextDocument
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ClientHandler $handler,
        private readonly LanguageServer $server,
    ) {
    }

    /**
     * Diagnostics notification are sent from the server to the client to signal results of validation runs.
     *
     * @param Diagnostic[] $diagnostics
     */
    public function publishDiagnostics(string $uri, array $diagnostics, ?int $version = null): void
    {
        if (!$this->server->client->clientConfiguration->provideDiagnostics) {
            return;
        }

        $this->server->logDebug("textDocument/publishDiagnostics");

        $this->handler->notify('textDocument/publishDiagnostics', [
            'uri' => $uri,
            'diagnostics' => $diagnostics,
            'version' => $version,
        ]);
    }

    /**
     * Removes the diagnostics of a document, also when diagnostics are turned off
     */
    public function clearDiagnostics(string $uri): void
    {
        $this->handler->notify('textDocument/publishDiagnostics', [
            'uri' => $uri,
            'diagnostics' => [],
        ]);
    }
}
