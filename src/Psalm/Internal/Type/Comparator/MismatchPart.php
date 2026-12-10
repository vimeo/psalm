<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

/**
 * The part of a type a reason of a mismatch is about
 *
 * @internal
 */
enum MismatchPart
{
    /** An entry of an array shape, named by its key */
    case Offset;

    /** The keys of an array or an iterable */
    case Keys;

    /** The values of an array or an iterable */
    case Values;

    /** A type param of a generic object, named by the template of the container's class */
    case TemplateParam;

    /** A parameter of a callable, named by its name, or by its position when it has none */
    case CallableParam;

    /** The return type of a callable */
    case CallableReturn;
}
