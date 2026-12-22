<?php

declare(strict_types=1);

namespace Psalm\Tests\Overlay;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Overlay\SnapshotServer;

final class SnapshotServerTest extends TestCase
{
    private const MB = 1024 * 1024;

    #[DataProvider('provideLimits')]
    public function testTheMemoryLimitSetsHowManyPassesRunAtOnce(?int $limit_mb, ?int $passes): void
    {
        $limit = $limit_mb === null ? null : $limit_mb * self::MB;

        $this->assertSame($passes, SnapshotServer::getMaxPasses(100 * self::MB, $limit));
    }

    /**
     * For a snapshot of 100 MB and the 256 MB of answers the server keeps
     *
     * @return iterable<string, array{int|null, int|null}>
     * @psalm-pure
     */
    public static function provideLimits(): iterable
    {
        yield 'no limit' => [null, null];
        yield 'room for several' => [1_000, 3];
        yield 'room for one, exactly' => [556, 1];
        yield 'a megabyte less' => [555, 0];
        yield 'not even room for the snapshot' => [300, 0];
    }
}
