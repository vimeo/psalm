<?php

declare(strict_types=1);

namespace Psalm\Plugin;

/**
 * What a plugin changes in the config file `psalm --init` creates (see PluginInitInterface)
 *
 * @api
 * @psalm-capabilities read-props|write-this-props|write-refs
 */
final class InitConfig
{
    /**
     * The `<psalm>` element of the new config. It doesn't show what the config has: each plugin says what it needs
     * without knowing what the others do, and Psalm puts the answers together.
     */
    public readonly ConfigElement $psalm;

    /** @var list<string> */
    private array $notes = [];

    /**
     * @internal
     * @param string $projectDir the absolute path of the directory the config file is created in
     * @param list<string> $sourcePaths what Psalm analyses without the plugins, relative to $projectDir: the directory
     *     given to `psalm --init`, src, the autoload directories of composer.json, or the directories and files with
     *     PHP code that Psalm finds if composer.json names none. Empty if there is none.
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $projectDir,
        public readonly array $sourcePaths,
    ) {
        $this->psalm = new ConfigElement('psalm');
    }

    /**
     * Tells the user something once the config file is created, on one line
     *
     * @psalm-external-mutation-free
     */
    public function note(string $text): void
    {
        $this->notes[] = $text;
    }

    /**
     * @internal
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getNotes(): array
    {
        return $this->notes;
    }
}
