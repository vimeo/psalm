<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner\UnresolvedConstant;

use Psalm\Internal\Scanner\UnresolvedConstantComponent;

/**
 * A valid expression, nested too deep in another one to be kept: its type is mixed
 *
 * @internal
 * @psalm-immutable
 */
final class TooDeepExpression extends UnresolvedConstantComponent
{
}
