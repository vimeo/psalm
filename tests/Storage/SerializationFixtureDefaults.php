<?php

declare(strict_types=1);

namespace Psalm\Tests\Storage;

use Override;

/**
 * @psalm-immutable
 */
final class SerializationFixtureDefaults extends SerializationFixtureParent
{
    /** Holds the parent's default, which isn't its own */
    protected string $protected = 'own default';

    public float $negative_zero = 0.0;

    public array $unchanged_default = ['a' => 1];

    /**
     * @psalm-capabilities read-props
     */
    public function __construct()
    {
        parent::__construct('parent readonly');
        $this->protected = '';
        $this->negative_zero = -0.0;
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function describe(): array
    {
        return [
            ...parent::describe(),
            'negative_zero' => (string) $this->negative_zero,
            'unchanged_default' => $this->unchanged_default,
        ];
    }
}
