<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Provider;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Provider\ClassLikeStorageProvider;

final class ClassLikeStorageProviderTest extends TestCase
{
    public function testTheErrorForAMissingStorageNamesTheClassAsGiven(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Could not get class storage for Missing\C3');

        (new ClassLikeStorageProvider())->get('Missing\C3');
    }
}
