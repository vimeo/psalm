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
    /** The container requires the part, and the input never has it */
    case Missing;

    /** The container requires the part, and the input may lack it */
    case PossiblyUndefined;

    /** The type of the part in the input does not fit its type in the container */
    case NotContained;

    /** The input has the part, and the container does not allow it */
    case Unexpected;
}
