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
use function is_array;
use function is_object;
use function realpath;

/**
 * Provides method handlers for all workspace/* methods
 *
 * @internal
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

        // the last event about a file tells what became of it, and an earlier deletion that it was replaced
        $latest_changes = [];
        $replaced = [];
        $reanalyze = false;
        foreach ($changes as $change) {
            $file_path = $this->server->uriToPath($change->uri);

            if ($composerLockFile === $file_path) {
                continue;
            }

            $this->codebase->file_provider->forgetContents($file_path);

            if ($this->server->reloadBaselineIfItIs($file_path)) {
                $reanalyze = true;
                continue;
            }

            if ($change->type !== FileChangeType::DELETED
                && ($latest_changes[$file_path]->type ?? null) === FileChangeType::DELETED
            ) {
                $replaced[$file_path] = true;
            }

            $latest_changes[$file_path] = $change;
        }

        // the open files may use what the changed files declare
        $open_files = $this->codebase->file_provider->getOpenFilesPath();
        $changed_files = [];
        foreach ($latest_changes as $file_path => $change) {
            if ($change->type === FileChangeType::DELETED) {
                $this->codebase->invalidateInformationForFile($file_path);
                $reanalyze = true;

                // the analysis of an open file publishes its diagnostics
                if (!isset($open_files[$file_path])) {
                    $this->server->clearDiagnosticsOfDeletedFile($change->uri);
                }

                continue;
            }

            $is_analyzed = $this->codebase->config->isInProjectDirs($file_path)
                && $this->project_analyzer->onchange_line_limit !== 0;

            // an open file is analyzed for its didChange, and is not read from disk
            if (isset($open_files[$file_path])) {
                if (!$is_analyzed && isset($replaced[$file_path])) {
                    $this->server->invalidateOnClose($file_path);
                }

                continue;
            }

            if ($is_analyzed) {
                $changed_files[$file_path] = $change->uri;
                $reanalyze = true;
            } elseif (isset($replaced[$file_path])) {
                // what was scanned of the file before it was deleted is out of date
                $this->codebase->invalidateInformationForFile($file_path);
            }
        }

        if ($reanalyze) {
            $this->server->queueFileAnalysisWithOpenedFiles($changed_files);
        }
    }

    /**
     * A notification sent from the client to the server to signal the change of configuration settings. Clients that
     * push settings send their psalm section along, the others are asked for it.
     *
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function didChangeConfiguration(mixed $settings = null): void
    {
        $this->server->logDebug(
            'workspace/didChangeConfiguration',
        );

        if (is_object($settings) && isset($settings->psalm)) {
            $this->server->client->applySettings($settings->psalm);
        } elseif (is_array($settings) && isset($settings['psalm'])) {
            $this->server->client->applySettings($settings['psalm']);
        } else {
            $this->server->client->refreshConfiguration();
        }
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
                $this->server->analyzeAgain($file, $arguments['uri']);
                break;
        }
    }
}
