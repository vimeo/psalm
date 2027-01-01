<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\CodeLocation;

/**
 * What a function-like declares to throw, for those that declare something
 *
 * @api
 */
final class FunctionLikeThrows
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @var array<string, bool>
     */
    public array $throws = [];

    /**
     * @var array<string, CodeLocation>
     */
    public array $throw_locations = [];

    /**
     * For each thrown class, the other classes of every intersection type (`A&B`) it is part of
     *
     * @var array<string, list<list<string>>>
     */
    public array $throw_intersections = [];

    /**
     * The templates declared as thrown (`@throws E`), by the class of their bound each stands for in $throws (only
     * those not also declared on their own): a call throws what it binds them to
     *
     * @var array<string, non-empty-list<array{string, string}>> the template's name and defining entity
     */
    public array $throw_templates = [];

    /**
     * Like $throw_templates, of the method this one implements or overrides without a docblock of its own: a call
     * binds them, and the body is checked against what they are bound to by the class
     *
     * @var array<string, non-empty-list<array{string, string}>>
     */
    public array $inherited_throw_templates = [];

    /**
     * The thrown classes that are also declared on their own (`@throws A` beside `@throws A&B`)
     *
     * @var array<string, true>
     */
    public array $throws_alone = [];
}
