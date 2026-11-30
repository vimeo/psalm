<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer\Server;

use InvalidArgumentException;
use LanguageServerProtocol\FileChangeType;
use LanguageServerProtocol\FileEvent;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Composer;
use Psalm\Internal\LanguageServer\LanguageServer;
use Psalm\Internal\Provider\FileReferenceProvider;

use function array_filter;
use function array_map;
use function in_array;
use function realpath;

/**
 * Provides method handlers for all workspace/* methods
 *
 * @internal
 * @psalm-suppress PossiblyUnusedProperty deps read only from reflection-invoked JSON-RPC handlers
 */
final class Workspace
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        protected LanguageServer $server,
        protected Codebase $codebase,
        protected ProjectAnalyzer $project_analyzer,
    ) {
    }

    /**
     * The watched files notification is sent from the client to the server when the client
     * detects changes to files and folders watched by the language client (note although
     * the name suggest that only file events are sent it is about file system events
     * which include folders as well). It is recommended that servers register for these
     * file system events using the registration mechanism. In former implementations clients
     * pushed file events without the server actively asking for it.
     *
     * @param FileEvent[] $changes
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function didChangeWatchedFiles(array $changes): void
    {
        $this->server->logDebug(
            'workspace/didChangeWatchedFiles',
        );

        $realFiles = array_filter(
            array_map(function (FileEvent $change) {
                try {
                    return $this->server->uriToPath($change->uri);
                } catch (InvalidArgumentException) {
                    return null;
                }
            }, $changes),
        );

        $composerLockFile = realpath(Composer::getLockFilePath($this->codebase->config->base_dir));
        if (in_array($composerLockFile, $realFiles)) {
            $this->server->logInfo('Composer.lock file changed. Reloading codebase');
            FileReferenceProvider::clearCache();
            $this->server->queueFileAnalysisWithOpenedFiles();
            return;
        }

        $open_files = $this->codebase->file_provider->getOpenFilesPath();
        $deleted = [];
        $changed = [];
        $recreated = [];
        foreach ($changes as $change) {
            $file_path = $this->server->uriToPath($change->uri);

            if ($composerLockFile === $file_path) {
                continue;
            }

            if (!isset($open_files[$file_path])) {
                // drops the contents read from disk before the change
                $this->codebase->file_provider->closeFile($file_path);
            }

            // the file as it is now decides, whatever the events about it and their order
            if ($this->codebase->file_provider->fileExists($file_path)) {
                $changed[$file_path] = $change->uri;

                if ($change->type === FileChangeType::DELETED) {
                    $recreated[$file_path] = true;
                }
            } else {
                $deleted[$file_path] = $change->uri;
            }
        }

        // before the other changes, so that their files are not analysed against the deleted ones
        if ($deleted) {
            $this->server->queueDeletedFilesAnalysis($deleted);
        }

        foreach ($changed as $file_path => $uri) {
            $analysed = $this->codebase->config->isInProjectDirs($file_path)
                && $this->project_analyzer->onchange_line_limit !== 0;

            // an open document is analysed for its didChange
            if (isset($open_files[$file_path])) {
                // what was scanned of a file not analysed is out of date once the editor no longer has it
                if (!$analysed && isset($recreated[$file_path])) {
                    $this->server->invalidateOnClose($file_path);
                }

                continue;
            }

            if (!$analysed) {
                // not analysed, but what was scanned of it before it was deleted is out of date
                if (isset($recreated[$file_path])) {
                    $this->codebase->invalidateInformationForFile($file_path);
                }

                continue;
            }

            $this->server->queueClosedFileAnalysis($file_path, $uri);
        }
    }

    // @codingStandardsIgnoreStart
    /**
     * A notification sent from the client to the server to signal the change of configuration settings.
     *
     * @psalm-suppress PossiblyUnusedMethod, UnusedParam, MissingParamType
     */
    public function didChangeConfiguration($settings): void
    {
        // @codingStandardsIgnoreEnd
        $this->server->logDebug(
            'workspace/didChangeConfiguration',
        );
        $this->server->client->refreshConfiguration();
    }

    // @codingStandardsIgnoreStart
    /**
     * The workspace/executeCommand request is sent from the client to the server to
     * trigger command execution on the server.
     *
     * @psalm-suppress PossiblyUnusedMethod, MissingParamType
     */
    public function executeCommand(string $command, $arguments): void
    {
        // @codingStandardsIgnoreEnd
        $this->server->logDebug(
            'workspace/executeCommand',
            [
                'command' => $command,
                'arguments' => $arguments,
            ],
        );

        switch ($command) {
            case 'psalm.analyze.uri':
                /** @var array{uri: string} */
                $arguments = (array) $arguments;
                $file = $this->server->uriToPath($arguments['uri']);
                $this->codebase->reloadFiles(
                    $this->project_analyzer,
                    [$file],
                    true,
                );

                $this->codebase->analyzer->addFilesToAnalyze(
                    [$file => $file],
                );
                $this->codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

                $this->server->emitVersionedIssues([$file => $arguments['uri']]);
                break;
        }
    }
}
