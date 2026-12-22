<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Composer;
use Symfony\Component\Filesystem\Path;

use function array_diff_assoc;
use function array_key_first;
use function glob;
use function hash;
use function implode;
use function is_dir;
use function serialize;

use const DIRECTORY_SEPARATOR;

/**
 * The project an overlay server has scanned. The reference index stamps its files; the rest here is what only a
 * process that starts looks at.
 *
 * @internal
 */
final class ProjectState
{
    /** The same for the same project, config and version of Psalm */
    public readonly string $identity;

    /**
     * @param array<string, ?string> $settings see stampSettings()
     * @psalm-capabilities read-props
     */
    public function __construct(
        private readonly ProjectAnalyzer $project_analyzer,
        private readonly ReferenceIndex $index,
        private readonly array $settings,
    ) {
        $this->identity = hash(
            'xxh128',
            serialize([$project_analyzer->getConfig()->computeHash(), $settings, $index->stamps]),
        );
    }

    /**
     * Before Psalm loads the plugins: older stamps than what it loaded are a change, newer ones would hide it
     *
     * @return array<string, ?string>
     */
    public static function stampSettings(Config $config): array
    {
        // every pass reads it, or the files in it
        $meta = $config->base_dir . DIRECTORY_SEPARATOR . '.phpstorm.meta.php';
        $files = is_dir($meta) ? glob($meta . '/*.meta.php') : [$meta];
        if ($files === false) {
            $files = [];
        }
        $files[] = Composer::getLockFilePath($config->base_dir);
        foreach ([$config->source_filename, $config->error_baseline] as $file) {
            if ($file !== null && $file !== '') {
                $files[] = Path::makeAbsolute($file, $config->base_dir);
            }
        }

        return ReferenceIndex::stampFiles($files)
            + ['a plugin' => hash('xxh128', implode("\0", $config->getPluginCacheDependencies()))];
    }

    /**
     * Why the project is not the one that was scanned, null if it is
     */
    public function getChange(): ?OverlayFailure
    {
        $settings = self::stampSettings($this->project_analyzer->getConfig());
        $changed = array_key_first(
            array_diff_assoc($settings, $this->settings) + array_diff_assoc($this->settings, $settings),
        );
        $reason = $changed !== null
            ? $changed . ' changed'
            : $this->index->getStaleReason($this->project_analyzer->findProjectFiles(), []);

        return $reason === null ? null : new OverlayFailure(
            OverlayFailure::PROJECT_CHANGED,
            'The project is not the one Psalm scanned (' . $reason . '): run `psalm --record-references` again, then'
                . ' send "projectChanged"',
        );
    }
}
