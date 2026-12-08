<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use Psalm\Codebase;

/**
 * @psalm-capabilities read-props|write-this-props|write-refs
 * @api
 */
final class AfterCodebasePopulatedEvent
{
    /** @var array<string, array<string, string>> */
    private array $file_analysis_fingerprints = [];

    /**
     * Called after codebase has been populated
     *
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
    ) {
    }

    /**
     * Registers a provider's complete map of analysis inputs, including an empty map.
     * These inputs may change analysis results without changing scanned declarations.
     *
     * @param array<string, string> $fingerprints Absolute project file paths and stable fingerprints.
     * @psalm-capabilities read-props|write-this-props
     */
    public function registerFileAnalysisFingerprints(string $provider, array $fingerprints): void
    {
        $this->file_analysis_fingerprints[$provider] = $fingerprints;
    }

    /**
     * @internal
     * @return array<string, array<string, string>>
     * @psalm-capabilities read-props
     */
    public function getFileAnalysisFingerprints(): array
    {
        return $this->file_analysis_fingerprints;
    }

    /** @psalm-mutation-free */
    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }
}
