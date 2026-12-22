<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Psalm\Config;
use Psalm\Internal\Composer;
use Symfony\Component\Filesystem\Path;

use function array_diff_key;
use function array_key_exists;
use function array_keys;
use function clearstatcache;
use function explode;
use function file_exists;
use function filectime;
use function hash;
use function is_string;
use function ksort;
use function serialize;
use function str_contains;

use const DIRECTORY_SEPARATOR;

/**
 * The project a snapshot was made of: what its files, its config, its plugins and its composer.lock held
 *
 * @internal
 */
final class ProjectState
{
    /**
     * @param string $identity the same in every process for the same project, config and version of Psalm
     * @param array<string, ?string> $stamps see ReferenceIndex
     * @param array<string, int> $change_times of the files that changed last before they were verified
     * @param array<string, string> $project_files with the extra files
     * @param list<string> $loaded_files the baseline, composer.lock and the files of the plugins
     */
    private function __construct(
        public readonly string $identity,
        private readonly array $stamps,
        private readonly array $change_times,
        private readonly array $project_files,
        public readonly array $loaded_files,
    ) {
    }

    /**
     * @param ReferenceIndex $index verified to describe the project as it is
     * @param array<string, string> $project_files with the extra files
     * @param int $verified_at when the verification started
     * @param array<string, ?string> $loaded_stamps of the baseline, composer.lock and the files of the plugins, taken
     *      before Psalm read them: older than what it read is a change, newer would be a stale answer
     */
    public static function take(
        Config $config,
        ReferenceIndex $index,
        array $project_files,
        int $verified_at,
        array $loaded_stamps,
    ): self {
        $stamps = $loaded_stamps + $index->stamps;
        ksort($stamps);
        ksort($project_files);

        $change_times = [];
        // Windows has the time the file was created. What was loaded before the verification can have changed since.
        foreach (DIRECTORY_SEPARATOR === '/' ? array_diff_key($index->stamps, $loaded_stamps) : [] as $file => $_) {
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
            array_keys($loaded_stamps),
        );
    }

    /**
     * Before Psalm reads the baseline, under the path the reference index has it
     *
     * @param array<string, mixed> $options
     * @return array<string, ?string>
     */
    public static function stampBaseline(array $options, Config $config): array
    {
        /** @var mixed $path */
        $path = $options['use-baseline'] ?? $config->error_baseline;

        return is_string($path) && $path !== ''
            ? ReferenceIndex::stampFiles([Path::makeAbsolute($path, $config->base_dir)])
            : [];
    }

    /**
     * Before Psalm loads the plugins: their files as the key of the caches has them
     *
     * @return array<string, ?string>
     */
    public static function stampPlugins(Config $config): array
    {
        $stamps = [];
        foreach ($config->getPluginCacheDependencies() as $dependency) {
            // the others are the names of the classes
            if (str_contains($dependency, "\0")) {
                [$file, $hash] = explode("\0", $dependency);
                $stamps[$file] = $hash === '' ? null : $hash;
            }
        }

        return $stamps;
    }

    /**
     * The stamp of composer.lock as Psalm read it, which can have waited for a cache since
     *
     * @return array<string, ?string>
     */
    public static function stampLockFile(string $root): array
    {
        $path = Composer::getLockFilePath($root);
        $contents = Composer::getLockFile($root);

        return [$path => $contents === '' && !file_exists($path) ? null : hash('xxh128', $contents)];
    }

    /**
     * How the project differs from what it was, null if it does not
     *
     * @param array<string, string> $project_files those there are now, with the extra files
     */
    public function getChange(array $project_files, Config $config): ?string
    {
        clearstatcache();

        if ($config->isFileChanged()) {
            return (string) $config->source_filename . ' changed, or a file it includes';
        }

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

        // not the other stub files: the recording run has no stamp of those that a plugin registers
        foreach ($config->findStubFilesInDirectories() as $file) {
            if (!array_key_exists($file, $this->stamps)) {
                return $file . ' is new';
            }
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
