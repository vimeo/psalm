<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

/**
 * @psalm-immutable
 * @internal
 */
final class Request
{
    /**
     * @param array<string, string> $overlays absolute path of the original file => contents that replace it
     * @param positive-int|null $timeout_ms
     */
    public function __construct(
        public readonly array $overlays,
        public readonly bool $whole_project = false,
        public readonly ?int $timeout_ms = null,
    ) {
    }
}
