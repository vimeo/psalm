<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Psalm\Config;
use Psalm\Internal\Composer;

use function array_keys;
use function hash;
use function ksort;
use function serialize;

/**
 * The project a snapshot was made of: what its files, its config and its composer.lock held
 *
 * @internal
 */
final class ProjectState
{
    /**
     * @param string $identity the same in every process for the same project, config and version of Psalm
     */
    private function __construct(public readonly string $identity)
    {
    }

    /**
     * @param ReferenceIndex $index verified to describe the project as it is
     * @param array<string, string> $project_files
     */
    public static function take(Config $config, ReferenceIndex $index, array $project_files): self
    {
        $covered_by_the_cache = [Composer::getLockFilePath($config->base_dir)];
        if ($config->source_filename !== null) {
            $covered_by_the_cache[] = $config->source_filename;
        }

        $stamps = $index->stamps + ReferenceIndex::stampFiles($covered_by_the_cache);
        ksort($stamps);
        ksort($project_files);

        return new self(hash('xxh128', serialize([$config->computeHash(), $stamps, array_keys($project_files)])));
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
