<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Crash\Plugin;

use LogicException;
use Override;
use Psalm\Plugin\EventHandler\ClassFilePathProviderInterface;

/**
 * A file path provider of the plugin package in this directory that throws
 *
 * @internal
 */
final class ThrowingFilePathProvider implements ClassFilePathProviderInterface
{
    /** @psalm-pure */
    #[Override]
    public static function getClassFilePath(string $class): ?string
    {
        throw new LogicException('the provider failed');
    }
}
