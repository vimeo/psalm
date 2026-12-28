<?php

declare(strict_types=1);

namespace App;

use Library\Base;
use Library\Child;
use Library\GrandChild;
use Library\Label;
use Library\MagicChild;
use Library\PreloadedChild;
use Library\User;

function assertion(Base $base, Child $child, mixed $of_base, mixed $of_child): void
{
    if ($base->check($of_base)) {
        /** @psalm-trace $of_base */
    }

    if ($child->check($of_child)) {
        /** @psalm-trace $of_child */
    }
}

function constants(): void
{
    $constant = Child::FORMAT;
    $inherited_constant = GrandChild::FORMAT;
    $preloaded = PreloadedChild::FORMAT;
    $global_constant = \Library\MODE;
    /** @psalm-trace $constant, $inherited_constant, $preloaded, $global_constant */
}

function properties(User $user, MagicChild $magic): void
{
    $property = $user->id;
    $magic_property = $magic->size;
    $own_magic_property = $magic->color;
    /** @psalm-trace $property, $magic_property, $own_magic_property */

    $magic->size = 1;
}

function template(Label $label): void
{
    $template = $label->get();
    /** @psalm-trace $template */
}
