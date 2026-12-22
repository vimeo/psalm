<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Closure;

use function array_shift;
use function in_array;
use function is_string;
use function microtime;

use const PHP_INT_MAX;

/**
 * One request answered by two passes, each in a process of its own: a plugin keeps what it likes in static properties,
 * which nothing resets. The overlay pass decides which files both passes analyse and says so first, so the pass without
 * the overlays starts while the overlay pass runs.
 *
 * What a new process gets: the overlays (none for the pass without them), what they no longer declare, the files to
 * analyse (null for every project file) and the identity of the project, see ProjectState.
 *
 * @psalm-import-type Envelope from Protocol
 * @psalm-import-type IssueArray from IssueDiff
 * @psalm-import-type Removed from RuntimeDeclarations
 * @psalm-type SpawnedPass = array{
 *     overlays: array<string, string>,
 *     removed: Removed,
 *     files: list<string>|null,
 *     whole_project: bool,
 *     identity: string,
 * }
 * @internal
 */
final class Job
{
    /** @var Envelope|null */
    public ?array $envelope = null;

    public ?OverlayFailure $failure = null;

    public ?Strategy $strategy = null;

    /** @var list<string>|null */
    public ?array $files = null;

    /** @var list<Closure(): void> what starts each pass that is still to run, the first one first */
    private array $waiting;

    /** @var array<string, string> what the overlaid files hold */
    private array $originals = [];

    private ?Worker $overlay_worker = null;

    private ?Worker $base_worker = null;

    /** @var list<IssueArray>|null */
    private ?array $overlay_issues = null;

    /** @var list<IssueArray>|null */
    private ?array $base_issues = null;

    /**
     * @param bool $can_fork whether the passes run in processes forked from the snapshot. Otherwise this process runs
     *      the overlay pass itself, once, while a new process runs the other one.
     * @param Closure(list<string>, bool): (list<IssueArray>|null) $memo_get
     * @param Closure(list<string>, bool, list<IssueArray>): void $memo_set
     * @param Closure(SpawnedPass, ?float): Worker $spawn a new process that runs one pass, given the deadline
     * @psalm-capabilities read-props
     */
    public function __construct(
        private readonly Engine $engine,
        public readonly Request $request,
        public readonly ?float $deadline,
        private readonly bool $can_fork,
        private readonly Closure $memo_get,
        private readonly Closure $memo_set,
        private readonly Closure $spawn,
    ) {
        $this->waiting = [$this->startOverlayPass(...)];
    }

    /**
     * How many passes run in processes of their own
     *
     * @psalm-capabilities read-props
     */
    public function countPasses(): int
    {
        return ($this->overlay_worker !== null ? 1 : 0) + ($this->base_worker !== null ? 1 : 0);
    }

    /**
     * Starts the passes that wait, at most that many
     *
     * @return bool false if one still waits
     */
    public function startPasses(int $room): bool
    {
        while ($this->waiting) {
            if ($room-- < 1) {
                return false;
            }

            $start = array_shift($this->waiting);
            try {
                $start();
            } catch (OverlayFailure $failure) {
                $this->fail($failure);
            }
        }

        return true;
    }

    private function startOverlayPass(): void
    {
        $engine = $this->engine;
        $request = $this->request;
        $this->originals = Engine::readOriginals($request);

        $pass = static function (Closure $send) use ($engine, $request): void {
            [$strategy, $files, $removed] = $engine->chooseFiles($request);
            $send(['strategy' => $strategy->value, 'files' => $files, 'removed' => $removed]);

            if ($strategy !== Strategy::Fresh) {
                $send(['issues' => $engine->analyze($files, $request->whole_project)]);
            }
        };

        if ($this->can_fork) {
            $this->overlay_worker = Worker::fork($pass);

            return;
        }

        $pass(function (array $frame): void {
            /** @var array<string, mixed> $frame */
            $this->onOverlayPassFrame($frame);
            // the other pass runs while this process analyses
            $this->startPasses(PHP_INT_MAX);
            if ($this->failure !== null) {
                throw $this->failure;
            }
        });
    }

    /**
     * @return list<resource>
     * @psalm-capabilities read-props
     */
    public function getStreams(): array
    {
        $streams = [];
        foreach ([$this->overlay_worker, $this->base_worker] as $worker) {
            if ($worker !== null) {
                $streams[] = $worker->stream;
            }
        }

        return $streams;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function isDone(): bool
    {
        return $this->envelope !== null || $this->failure !== null;
    }

    /**
     * Reads what the processes sent. It starts none: a pass that is due then waits for startPasses().
     */
    public function poll(): void
    {
        if ($this->isDone()) {
            return;
        }

        if ($this->deadline !== null && microtime(true) >= $this->deadline) {
            $this->fail(new OverlayFailure(OverlayFailure::TIMEOUT, 'The request did not finish in time'));

            return;
        }

        while (($frame = $this->receive($this->overlay_worker)) !== null) {
            $this->onOverlayPassFrame($frame);
        }

        if (($frame = $this->receive($this->base_worker)) !== null) {
            /** @var array{issues: list<IssueArray>} $frame */
            $this->base_issues = $frame['issues'];
            $this->base_worker?->kill();
            $this->base_worker = null;
        }

        if ($this->failure === null && $this->files !== null && $this->strategy !== null
            && $this->overlay_issues !== null && $this->base_issues !== null
        ) {
            ($this->memo_set)($this->files, $this->request->whole_project, $this->base_issues);
            $this->envelope = $this->engine->buildEnvelope(
                $this->request,
                $this->originals,
                $this->strategy,
                $this->files,
                $this->base_issues,
                $this->overlay_issues,
            );
            $this->stop();
        }
    }

    public function fail(OverlayFailure $failure): void
    {
        if (!$this->isDone()) {
            $this->failure = $failure;
        }

        $this->stop();
    }

    /**
     * The next frame of a worker, null if there is none yet, or if the request failed
     *
     * @return array<string, mixed>|null
     */
    private function receive(?Worker $worker): ?array
    {
        if ($worker === null || $this->isDone()) {
            return null;
        }

        $frame = $worker->receive();

        if ($frame === null && $worker->closed) {
            $this->fail(new OverlayFailure(
                OverlayFailure::WORKER_FAILED,
                'A worker stopped without an answer: it crashed or ran out of memory (see STDERR), or code of the'
                    . ' project printed something',
            ));
        }

        if (isset($frame['error'])) {
            $this->fail(self::getFailure($frame['kind'] ?? null, $frame['error']));

            return null;
        }

        return $frame;
    }

    /**
     * The failure another process sent
     *
     * @psalm-pure
     */
    private static function getFailure(mixed $kind, mixed $message): OverlayFailure
    {
        return new OverlayFailure(
            in_array($kind, OverlayFailure::KINDS, true) ? $kind : OverlayFailure::WORKER_FAILED,
            is_string($message) ? $message : 'A process failed without a message',
        );
    }

    /**
     * What the overlay pass sends: the files it chose, then the issues
     *
     * @param array<string, mixed> $frame
     */
    private function onOverlayPassFrame(array $frame): void
    {
        if (isset($frame['issues'])) {
            /** @var array{issues: list<IssueArray>} $frame */
            $this->overlay_issues = $frame['issues'];
            $this->overlay_worker?->kill();
            $this->overlay_worker = null;

            return;
        }

        /** @var array{strategy: string, files: list<string>, removed: Removed} $frame */
        $this->strategy = Strategy::tryFrom($frame['strategy']);
        if ($this->strategy === null) {
            $this->fail(new OverlayFailure(
                OverlayFailure::WORKER_FAILED,
                'A worker answered with an unknown strategy: ' . $frame['strategy'],
            ));

            return;
        }
        $this->onFilesChosen($frame['files'], $frame['removed']);
    }

    /**
     * @param list<string> $files
     * @param Removed $removed
     */
    private function onFilesChosen(array $files, array $removed): void
    {
        $this->files = $files;

        if ($this->strategy === Strategy::Fresh) {
            // the process that chose the files scanned the project as it is first
            $this->overlay_worker?->kill();
            $this->overlay_worker = null;
            $this->waiting[] = function () use ($files, $removed): void {
                $this->overlay_worker = $this->spawn($files, $this->request->overlays, $removed);
            };
        }

        $this->base_issues = $files ? ($this->memo_get)($files, $this->request->whole_project) : [];

        if ($this->base_issues === null) {
            $this->waiting[] = $this->startBasePass(...);
        }
    }

    private function startBasePass(): void
    {
        $engine = $this->engine;
        $files = $this->files ?? [];
        $whole_project = $this->request->whole_project;

        $this->base_worker = $this->can_fork
            ? Worker::fork(static function (Closure $send) use ($engine, $files, $whole_project): void {
                $send(['issues' => $engine->analyze($files, $whole_project)]);
            })
            : $this->spawn($files, [], ['functions' => [], 'constants' => []]);
    }

    /**
     * @param list<string> $files
     * @param array<string, string> $overlays
     * @param Removed $removed
     */
    private function spawn(array $files, array $overlays, array $removed): Worker
    {
        return ($this->spawn)([
            'overlays' => $overlays,
            'removed' => $removed,
            'files' => $files === $this->engine->getProjectFileList() ? null : $files,
            'whole_project' => $this->request->whole_project,
            'identity' => $this->engine->state->identity,
        ], $this->deadline);
    }

    private function stop(): void
    {
        $this->waiting = [];
        $this->overlay_worker?->kill();
        $this->base_worker?->kill();
        $this->overlay_worker = null;
        $this->base_worker = null;
    }
}
