<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

/**
 * What the receiver of a `?->` link is before the link
 *
 * @internal
 */
enum NullsafeReceiverState
{
    /** The receiver cannot be null */
    case NotNull;

    /** The receiver can be null */
    case Nullable;

    /** The receiver is a variable that may be undefined, or an item that the array may not have */
    case Undefined;
}
