<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

/**
 * How a part of the input fails to fit the container. The lines of the reasons are printed in the order of the
 * cases: what the input lacks before what it holds wrongly
 *
 * @internal
 */
enum MismatchKind
{
    /**
     * The container requires the part, and the input never has it; for a parameter of a callable, the input requires
     * it, and the container never passes it
     */
    case Missing;

    /** The container requires the part, and the input may lack it */
    case PossiblyUndefined;

    /** The type of the part in the input does not fit its type in the container */
    case NotContained;

    /** The type of an invariant part in the input fits its type in the container, but is not the same */
    case NotIdentical;

    /** The type of a contravariant part in the input does not hold its type in the container */
    case NotAccepted;

    /** The input has the part, and the container does not allow it */
    case Unexpected;
}
