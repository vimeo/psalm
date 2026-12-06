<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin\Hook;

use Override;
use Psalm\Plugin\EventHandler\Event\MethodExistenceProviderEvent;
use Psalm\Plugin\EventHandler\MethodExistenceProviderInterface;

/**
 * @psalm-suppress UnusedClass registered as a plugin via test config, instantiated by reflection
 */
final class SealedStaticMethodProvider implements MethodExistenceProviderInterface
{
    /**
     * @return array<string>
     * @psalm-pure
     */
    #[Override]
    public static function getClassLikeNames(): array
    {
        return ['Ns\SealedStatic', 'Ns\NoMagic'];
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public static function doesMethodExist(MethodExistenceProviderEvent $event): ?bool
    {
        return $event->getMethodNameLowercase() === 'hello' ? true : null;
    }
}
