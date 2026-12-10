<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

/**
 * The part of a type a MismatchReason names
 *
 * @internal
 */
enum MismatchPart
{
    /** An entry of an array shape, named by its key */
    case Offset;
}
