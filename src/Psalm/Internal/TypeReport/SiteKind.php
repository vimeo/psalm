<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

/**
 * What a place in the code is, as the type report names it
 *
 * @internal
 */
enum SiteKind: string
{
    case Assign = 'assign';
    case Call = 'call';
    case Method = 'method';
    case StaticMethod = 'static-method';
    case New = 'new';
    case Property = 'property';
    case StaticProperty = 'static-property';
    case Return = 'return';
}
