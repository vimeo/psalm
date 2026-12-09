<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\NullCancellation;
use ArrayObject;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Fork\Snapshot;

use function memory_get_usage;

final class SnapshotTest extends TestCase
{
    public function testTheMemoryFreedBeforeTheCopyIsReturnedToTheSystem(): void
    {
        if (!Snapshot::isSupported()) {
            $this->markTestSkipped('The process cannot be copied');
        }

        // many small objects, as the statements of a scanned file are
        $objects = [];
        for ($i = 0; $i < 500_000; $i++) {
            $objects[] = new ArrayObject([$i]);
        }

        $this->assertCount(500_000, $objects);
        $allocated = memory_get_usage(true);
        unset($objects);

        $this->assertSame('done', Snapshot::run(static fn(): string => 'done', new NullCancellation()));

        // returned before the copy, which would otherwise rewrite every free slot as it starts
        $this->assertLessThan($allocated - 50_000_000, memory_get_usage(true));
    }
}
