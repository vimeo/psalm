<?php

declare(strict_types=1);

namespace Psalm\Tests\Storage;

use Psalm\Internal\NotSerialized;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

final class SerializationFixtureNotSerialized
{
    use UnserializeMemoryUsageSuppressionTrait;

    #[NotSerialized]
    public ?string $public_memo = null;

    #[NotSerialized]
    private ?string $private_memo = null;

    public function __construct(public string $kept)
    {
    }

    public function fill(): void
    {
        $this->public_memo = 'public';
        $this->private_memo = 'private';
    }

    /**
     * @return array{?string, ?string}
     */
    public function getMemos(): array
    {
        return [$this->public_memo, $this->private_memo];
    }
}
