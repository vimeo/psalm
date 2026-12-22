<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\IssueBuffer;
use Symfony\Component\Filesystem\Path;

use function array_keys;
use function array_map;
use function file_get_contents;
use function in_array;
use function realpath;
use function sort;

/**
 * A project scanned once and never populated (the snapshot), and the parts of an answer that need it. Each pass runs in
 * a process of its own, as it populates the snapshot: one forked from this one, or a new one, see Job.
 *
 * @psalm-import-type Envelope from Protocol
 * @psalm-import-type IssueArray from IssueDiff
 * @psalm-import-type Removed from RuntimeDeclarations
 * @internal
 */
final class Engine
{
    /**
     * @param array<string, string> $project_files
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $baseline
     * @param list<string> $registry_files files whose functions and constants the scan registered globally
     * @param list<string> $not_checked the passes over the whole project the configuration runs
     * @param list<string> $not_modelled the names of the plugins: what their hooks read is not known
     * @param bool $taint whether the configuration runs a taint analysis
     */
    public function __construct(
        public readonly ProjectAnalyzer $project_analyzer,
        public readonly array $project_files,
        public readonly ReferenceIndex $index,
        public readonly ProjectState $state,
        private readonly array $baseline,
        private readonly array $registry_files,
        private readonly array $not_checked,
        private readonly array $not_modelled,
        private readonly bool $taint,
    ) {
    }

    /**
     * Builds the snapshot: what check() scans, nothing populated, no taint analysis
     *
     * @param array<string, string> $overlays registered before anything is scanned (Strategy::Fresh)
     * @param Removed $removed what the overlays no longer declare, see RuntimeDeclarations
     * @return array{array<string, string>, bool} the project files, and whether the configuration runs taints
     */
    public static function scanSnapshot(
        ProjectAnalyzer $project_analyzer,
        array $overlays = [],
        array $removed = ['functions' => [], 'constants' => []],
    ): array {
        $codebase = $project_analyzer->getCodebase();
        $taint = $codebase->taint_flow_graph !== null;
        $codebase->taint_flow_graph = null;
        $codebase->code_use_graph->record_edges = false;

        foreach ($overlays as $path => $contents) {
            $codebase->addTemporaryFileChanges($path, $contents);
        }

        $project_files = $project_analyzer->scanWithoutPopulating();
        RuntimeDeclarations::forget($project_analyzer->getConfig(), $removed);

        return [$project_files, $taint];
    }

    /**
     * @throws OverlayFailure
     */
    public function validate(Request $request): void
    {
        $config = $this->project_analyzer->getConfig();
        $snapshot_inputs = array_map(
            self::canonical(...),
            [
                ...ReferenceIndex::getInputFiles($config),
                ...$this->state->loaded_files,
                ...($config->source_filename !== null ? [$config->source_filename] : []),
            ],
        );

        foreach (array_keys($request->overlays) as $path) {
            if (in_array(self::canonical($path), $snapshot_inputs, true)) {
                throw new OverlayFailure(
                    OverlayFailure::INVALID_OVERLAY,
                    $path . ' configures the analysis: it cannot be overlaid',
                );
            }
        }
    }

    private static function canonical(string $path): string
    {
        $real = realpath($path);

        return $real === false ? $path : $real;
    }

    /**
     * The overlay pass up to the choice of the files to analyse, in a process that is not usable afterwards
     *
     * @return array{Strategy, list<string>, Removed} and what a fresh run forgets, see RuntimeDeclarations
     * @throws OverlayFailure
     */
    public function chooseFiles(Request $request): array
    {
        $paths = array_keys($request->overlays);
        $codebase = $this->project_analyzer->getCodebase();
        $declarations = RuntimeDeclarations::getDeclarations($codebase, $paths);
        $signatures = Pass::applyOverlays($this->project_analyzer, $request->overlays);
        $removed = RuntimeDeclarations::getRemoved(
            $declarations,
            RuntimeDeclarations::getDeclarations($codebase, $paths),
        );
        RuntimeDeclarations::forget($this->project_analyzer->getConfig(), $removed);

        $registry_files = $this->registry_files;
        $config = $this->project_analyzer->getConfig();
        if ($config->all_functions_global || $config->all_constants_global) {
            $registry_files = [...$registry_files, ...$paths];
        }

        [$strategy, $members] = Pass::classify($signatures, $registry_files);

        foreach ($paths as $path) {
            if (IssueBuffer::getIssuesDataForFile($path)) {
                // the scan reports some issues itself (a method declared twice, a syntax error): those of the file as
                // it is on disk are still there, next to those of the overlay
                $strategy = Strategy::Fresh;
            }
        }

        if ($strategy === Strategy::Fresh) {
            // another process loads the project as it is now, and would fail for a reason of its own
            $this->requireUnchangedProject();
            Pass::rejectRemovedLoadedClass($signatures, $this->registry_files);
        }

        if ($request->whole_project) {
            // every project file, in a fresh process too when the scan registered what changed
            $strategy = $strategy === Strategy::Fresh ? Strategy::Fresh : Strategy::WholeProject;
            $members = [];
        }

        return [
            $strategy,
            Pass::getAffectedFiles($strategy, $paths, $members, $this->index, $this->project_files),
            $removed,
        ];
    }

    /**
     * One pass, in a process that is not usable afterwards
     *
     * @param list<string> $files
     * @return list<IssueArray>
     * @throws OverlayFailure if the project is not the one that was scanned any more
     */
    public function analyze(array $files, bool $whole_project): array
    {
        try {
            return $files ? Pass::analyze($this->project_analyzer, $files, $whole_project, $this->taint) : [];
        } finally {
            // also when it failed: the analysis reads the files again
            $this->requireUnchangedProject();
        }
    }

    /**
     * @throws OverlayFailure
     */
    private function requireUnchangedProject(): void
    {
        $change = $this->state->getChange(
            $this->project_analyzer->findProjectFiles() + $this->project_analyzer->findExtraFiles(),
            $this->project_analyzer->getConfig(),
        );
        if ($change !== null) {
            throw ProjectState::getFailure($change);
        }
    }

    /**
     * @return list<string>
     * @psalm-capabilities read-props
     */
    public function getProjectFileList(): array
    {
        $files = array_keys($this->project_files);
        sort($files);

        return $files;
    }

    /**
     * What the overlaid files hold. Read before the passes, which find out whether the project changed meanwhile.
     *
     * @return array<string, string>
     * @throws OverlayFailure
     */
    public static function readOriginals(Request $request): array
    {
        $originals = [];
        foreach (array_keys($request->overlays) as $path) {
            $contents = @file_get_contents($path);
            if ($contents === false) {
                throw ProjectState::getFailure($path . ' changed');
            }

            $originals[$path] = $contents;
        }

        return $originals;
    }

    /**
     * Reads no file: each pass has found the project unchanged after it read the last one, see analyze()
     *
     * @param array<string, string> $originals see readOriginals()
     * @param list<string> $files
     * @param list<IssueArray> $base_issues
     * @param list<IssueArray> $overlay_issues
     * @return Envelope
     */
    public function buildEnvelope(
        Request $request,
        array $originals,
        Strategy $strategy,
        array $files,
        array $base_issues,
        array $overlay_issues,
    ): array {
        $config = $this->project_analyzer->getConfig();

        $contents = [];
        foreach ($originals as $path => $original) {
            $contents[$path] = [$original, $request->overlays[$path] ?? ''];
        }

        $new_issues = IssueDiff::getNewIssues(
            $base_issues,
            $overlay_issues,
            $contents,
            $this->baseline,
            $config,
            $this->index->issues,
        );

        return Protocol::envelope(
            $new_issues,
            array_map(static fn(string $file): string => self::relativePath($config, $file), $files),
            $request->whole_project ? [] : $this->not_checked,
            $this->not_modelled,
            $strategy,
        );
    }

    private static function relativePath(Config $config, string $file): string
    {
        return Path::makeRelative($file, $config->base_dir);
    }
}
