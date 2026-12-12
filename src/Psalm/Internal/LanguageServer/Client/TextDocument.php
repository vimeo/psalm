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
     * The documents that the client shows diagnostics for, open or not
     *
     * @var array<string, true>
     */
    private array $with_diagnostics = [];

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

        if ($diagnostics === []) {
            unset($this->with_diagnostics[$uri]);
        } else {
            $this->with_diagnostics[$uri] = true;
        }

        $this->handler->notify('textDocument/publishDiagnostics', [
            'uri' => $uri,
            'diagnostics' => $diagnostics,
            'version' => $version,
        ]);
    }

    /**
     * Whether the client shows diagnostics for the document
     *
     * @psalm-mutation-free
     */
    public function hasDiagnostics(string $uri): bool
    {
        return isset($this->with_diagnostics[$uri]);
    }

    /**
     * Removes the diagnostics of a document, also when diagnostics are turned off
     */
    public function clearDiagnostics(string $uri): void
    {
        unset($this->with_diagnostics[$uri]);

        $this->handler->notify('textDocument/publishDiagnostics', [
            'uri' => $uri,
            'diagnostics' => [],
        ]);
    }

    /**
     * Removes the diagnostics of every document that has some
     */
    public function clearAllDiagnostics(): void
    {
        foreach ($this->with_diagnostics as $uri => $_) {
            $this->clearDiagnostics($uri);
        }
    }
}
