<?php

declare(strict_types=1);

namespace Billing\Plugin;

use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;
use Rates\Rates;
use RuntimeException;

/** The type of a service is the class of the object the application has for it */
final class Container implements AfterClassLikeVisitInterface, MethodReturnTypeProviderInterface
{
    private static ?string $class = null;

    public static function boot(): void
    {
        try {
            self::$class = (new Rates())::class;
        } catch (RuntimeException) {
            self::$class = null;
        }
    }

    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
    {
        if ($event->getStorage()->name === 'Billing\Services') {
            $event->getCodebase()->scanner->queueClassLikeForScanning('Rates\Rates');
        }
    }

    public static function getClassLikeNames(): array
    {
        return ['Billing\Services'];
    }

    public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
    {
        return self::$class !== null && $event->getMethodNameLowercase() === 'rates'
            ? new Union([new TNamedObject(self::$class)])
            : null;
    }
}
