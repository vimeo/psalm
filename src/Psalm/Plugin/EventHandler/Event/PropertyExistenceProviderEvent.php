<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\StatementsSource;

/**
 * @psalm-immutable
 * @api
 */
final readonly class PropertyExistenceProviderEvent
{
    /**
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private string $fq_classlike_name,
        private string $property_name,
        private bool $read_mode,
        private ?StatementsSource $source = null,
        private ?Context $context = null,
        private ?CodeLocation $code_location = null,
    ) {
    }

    public function getFqClasslikeName(): string
    {
        return $this->fq_classlike_name;
    }

    public function getPropertyName(): string
    {
        return $this->property_name;
    }

    public function isReadMode(): bool
    {
        return $this->read_mode;
    }

    public function getSource(): ?StatementsSource
    {
        return $this->source;
    }

    public function getContext(): ?Context
    {
        return $this->context;
    }

    public function getCodeLocation(): ?CodeLocation
    {
        return $this->code_location;
    }
}
