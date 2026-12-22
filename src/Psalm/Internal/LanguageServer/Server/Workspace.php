<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer\Server;

use AdvancedJsonRpc\Error;
use AdvancedJsonRpc\ErrorCode;
use LanguageServerProtocol\FileChangeType;
use LanguageServerProtocol\FileEvent;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Composer;
use Psalm\Internal\LanguageServer\LanguageServer;

use function is_array;
use function is_object;
use function is_string;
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

        $composer_lock_file = realpath(Composer::getLockFilePath($this->codebase->config->getProjectRoot()));

        // the open files may use what the changed files declare
        $reanalyze = false;
        $changed_files = [];
        foreach ($changes as $change) {
            if (!LanguageServer::isFileUri($change->uri)) {
                continue;
            }

            $file_path = $this->server->uriToPath($change->uri);

            if ($file_path === $composer_lock_file) {
                $this->server->logInfo('Composer.lock file changed. Analyzing the open files again');
                $this->server->analyzeAllMethods();
                $reanalyze = true;
                continue;
            }

            $this->codebase->file_provider->forgetContents($file_path);

            if ($this->server->reloadBaselineIfItIs($file_path)) {
                $reanalyze = true;
                continue;
            }

            $in_project = $this->codebase->config->isInProjectDirs($file_path);

            // a file that is back, e.g. of a package that composer replaced, only changed
            if ($change->type === FileChangeType::DELETED && !$this->codebase->fileExists($file_path)) {
                // e.g. the generated files of a cache
                if (!$in_project && !$this->codebase->file_storage_provider->has($file_path)) {
                    continue;
                }

                $this->codebase->invalidateInformationForFile($file_path);
                $reanalyze = true;
                continue;
            }

            if (!$in_project) {
                continue;
            }

            if ($this->project_analyzer->onchange_line_limit === 0) {
                continue;
            }

            //If the file is currently open then dont analyze it because its tracked in didChange
            if (!isset($this->codebase->file_provider->getOpenFilesPath()[$file_path])) {
                $changed_files[$file_path] = $change->uri;
                $reanalyze = true;
            } elseif (!$this->codebase->file_storage_provider->has($file_path)) {
                // it was opened before it was on disk, so it is not analyzed yet
                $reanalyze = true;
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
     * @param array|object|null $settings the type tells the dispatcher that it may be an array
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

    /**
     * The workspace/executeCommand request is sent from the client to the server to
     * trigger command execution on the server.
     *
     * @param string $command the name of the command; the dispatcher finds the tag of a parameter by its position
     * @param array|object|null $arguments the type tells the dispatcher that it may be an array
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function executeCommand(string $command, mixed $arguments = null): void
    {
        $this->server->logDebug(
            'workspace/executeCommand',
            [
                'command' => $command,
                'arguments' => $arguments,
            ],
        );

        switch ($command) {
            case 'psalm.analyze.uri':
                // LSP has a list of arguments, whose first one is the object here; some clients send only the object
                $argument = is_array($arguments) ? $arguments[0] ?? null : $arguments;

                if (!is_object($argument) || !isset($argument->uri) || !is_string($argument->uri)) {
                    throw new Error('psalm.analyze.uri needs an argument with a `uri`', ErrorCode::INVALID_PARAMS);
                }

                $this->server->analyzeAgain($this->server->uriToPath($argument->uri), $argument->uri);
                break;
        }
    }
}
