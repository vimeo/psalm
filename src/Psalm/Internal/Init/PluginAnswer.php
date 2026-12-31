<?php

declare(strict_types=1);

namespace Psalm\Internal\Init;

/**
 * What a plugin says about the config `psalm --init` creates
 *
 * @internal
 * @psalm-immutable
 */
final readonly class PluginAnswer
{
    /**
     * @param list<ConfigChange> $changes
     * @param list<string> $notes
     * @param ?string $error why there is no answer
     * @param bool $is_loadable false if the class of the plugin could not be loaded
     */
    public function __construct(
        public array $changes = [],
        public array $notes = [],
        public ?string $error = null,
        public bool $is_loadable = true,
    ) {
    }
}
