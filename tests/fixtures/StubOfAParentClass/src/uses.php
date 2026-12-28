<?php

declare(strict_types=1);

namespace App;

use Generator;
use Library\AnnotatedMarker;
use Library\Base;
use Library\Child;
use Library\ChildPromise;
use Library\GrandChild;
use Library\Label;
use Library\MagicChild;
use Library\MailJob;
use Library\OwnPromise;
use Library\PreloadedChild;
use Library\SubMarker;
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
    /** @psalm-trace $constant, $inherited_constant, $preloaded */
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

function throws(MailJob $job): void
{
    $job->run();
}

/**
 * @psalm-pure
 */
function marker(SubMarker $marker): int
{
    return $marker->mark();
}

/**
 * @psalm-pure
 */
function annotated_marker(AnnotatedMarker $marker): int
{
    return $marker->mark();
}

/**
 * @return Generator<int, ChildPromise|OwnPromise, mixed, void>
 */
function yields(ChildPromise $child, OwnPromise $own): Generator
{
    $of_child_promise = yield $child;
    $of_own_promise = yield $own;
    /** @psalm-trace $of_child_promise, $of_own_promise */
}
