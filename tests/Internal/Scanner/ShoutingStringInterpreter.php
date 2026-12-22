<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Scanner;

use Override;
use Psalm\Plugin\EventHandler\Event\StringInterpreterEvent;
use Psalm\Plugin\EventHandler\StringInterpreterInterface;
use Psalm\Type\Atomic\TLiteralString;

use function strtoupper;

/**
 * Changes the type of the strings of the stubs as they are scanned
 */
final class ShoutingStringInterpreter implements StringInterpreterInterface
{
    /**
     * @psalm-mutation-free
     */
    #[Override]
    public static function getTypeFromValue(StringInterpreterEvent $event): TLiteralString
    {
        return new TLiteralString(strtoupper($event->getValue()) . '!');
    }
}
