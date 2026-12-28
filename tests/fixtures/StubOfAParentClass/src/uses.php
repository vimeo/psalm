<?php

declare(strict_types=1);

namespace App;

use Library\Base;
use Library\Child;

function uses(Base $base, Child $child, mixed $of_base, mixed $of_child): string
{
    if ($base->check($of_base)) {
        /** @psalm-trace $of_base */
    }

    if ($child->check($of_child)) {
        /** @psalm-trace $of_child */
    }

    $format = Child::FORMAT;
    /** @psalm-trace $format */

    return $format . \Library\describe($base);
}
