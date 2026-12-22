<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler;

use Psalm\Plugin\EventHandler\Event\StringInterpreterEvent;
use Psalm\Type\Atomic\TLiteralString;

/**
 * @api
 */
interface StringInterpreterInterface
{
    /**
     * Called when Psalm builds the type of a literal string
     *
     * Return null to leave it to the next event handler, then to Psalm.
     */
    public static function getTypeFromValue(StringInterpreterEvent $event): ?TLiteralString;
}
