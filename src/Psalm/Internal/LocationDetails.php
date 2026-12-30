<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\CodeLocation;

/**
 * What few code locations have, apart from them so that the others don't reserve room for it
 *
 * @internal
 */
final class LocationDetails
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        /** The text to select in the code of the location */
        public readonly ?string $text = null,
        public readonly ?CodeLocation $previous_location = null,
        /** Null until something of it is asked for */
        public ?LocatedCode $located_code = null,
    ) {
    }
}
