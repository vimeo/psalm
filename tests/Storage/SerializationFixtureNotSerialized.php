<?php

declare(strict_types=1);

namespace Psalm\Tests\Storage;

use Psalm\Internal\NotSerialized;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

/**
 * @psalm-immutable
 */
final class SerializationFixtureNotSerialized
{
    use UnserializeMemoryUsageSuppressionTrait;

    #[NotSerialized]
    public ?string $public_memo = null;

    #[NotSerialized]
    private ?string $private_memo = null;

    public function __construct(public string $kept, string $memo)
    {
        $this->public_memo = $memo;
        $this->private_memo = $memo;
    }

    /**
     * @return array{?string, ?string}
     */
    public function getMemos(): array
    {
        return [$this->public_memo, $this->private_memo];
    }
}
