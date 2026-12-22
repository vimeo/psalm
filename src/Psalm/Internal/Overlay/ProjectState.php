<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Psalm\Config;
use Psalm\Internal\Composer;

use function array_diff_key;
use function array_keys;
use function clearstatcache;
use function filectime;
use function hash;
use function ksort;
use function serialize;

use const DIRECTORY_SEPARATOR;

/**
 * The project a snapshot was made of: what its files, its config and its composer.lock held
 *
 * @internal
 */
final class ProjectState
{
    /**
     * @param string $identity the same in every process for the same project, config and version of Psalm
     * @param array<string, ?string> $stamps see ReferenceIndex
     * @param array<string, int> $change_times of the files that changed last before they were verified
     * @param array<string, string> $project_files
     */
    private function __construct(
        public readonly string $identity,
        private readonly array $stamps,
        private readonly array $change_times,
        private readonly array $project_files,
    ) {
    }

    /**
     * @param ReferenceIndex $index verified to describe the project as it is
     * @param array<string, string> $project_files
     * @param int $verified_at when the verification started
     */
    public static function take(
        Config $config,
        ReferenceIndex $index,
        array $project_files,
        int $verified_at,
    ): self {
        $covered_by_the_cache = [Composer::getLockFilePath($config->base_dir)];
        if ($config->source_filename !== null) {
            $covered_by_the_cache[] = $config->source_filename;
        }

        $stamps = $index->stamps + ReferenceIndex::stampFiles($covered_by_the_cache);
        ksort($stamps);
        ksort($project_files);

        $change_times = [];
        // Windows has the time the file was created
        foreach (DIRECTORY_SEPARATOR === '/' ? $stamps : [] as $file => $_) {
            $change_time = @filectime($file);
            // times are whole seconds: another change within this one would not show
            if ($change_time !== false && $change_time < $verified_at) {
                $change_times[$file] = $change_time;
            }
        }

        return new self(
            hash('xxh128', serialize([$config->computeHash(), $stamps, array_keys($project_files)])),
            $stamps,
            $change_times,
            $project_files,
        );
    }

    /**
     * How the project differs from what it was, null if it does not
     *
     * @param array<string, string> $project_files those there are now
     */
    public function getChange(array $project_files): ?string
    {
        clearstatcache();

        foreach ($this->stamps as $file => $stamp) {
            // hashing every file would take a tenth of the time of a request
            if (isset($this->change_times[$file]) && @filectime($file) === $this->change_times[$file]) {
                continue;
            }

            if (!ReferenceIndex::isUnchanged($file, $stamp)) {
                return $file . ' changed';
            }
        }

        foreach (array_diff_key($project_files, $this->project_files) as $file) {
            return $file . ' is new';
        }

        foreach (array_diff_key($this->project_files, $project_files) as $file) {
            return $file . ' is not a project file any more';
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    public static function getFailure(string $change): OverlayFailure
    {
        return new OverlayFailure(
            OverlayFailure::PROJECT_CHANGED,
            'The project is not the one Psalm scanned (' . $change . '): run `psalm --record-references` again, then'
                . ' send "projectChanged" or start again',
        );
    }
}
