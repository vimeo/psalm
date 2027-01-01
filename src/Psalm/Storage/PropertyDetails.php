<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\Type\Union;

/**
 * The properties of a property that few of them fill
 *
 * @api
 */
final class PropertyDetails
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * The taints a read of the property is a source of (`@psalm-taint-source`): null without the annotation, which
     * leaves the sources of the property it overrides or implements, and 0 for `@psalm-taint-source none`
     *
     * @internal
     */
    public ?int $taint_source_types = null;

    /**
     * The type the property has from its own declaration, when $type is inherited
     *
     * @internal
     */
    public ?Union $own_type = null;

    public ?Union $suggested_type = null;

    /**
     * The `analysis_php_version_id` at which this property became available (from its own `@since`
     * tag). Null unless explicitly versioned; the owning class's
     * {@see ClassLikeStorage::$since_php_version_id} applies otherwise.
     */
    public ?int $since_php_version_id = null;

    /**
     * @var list<AttributeStorage>
     */
    public array $attributes = [];

    /**
     * @var array<int, string>
     */
    public array $suppressed_issues = [];

    public ?PropertyHookStorage $hook_get = null;

    public ?PropertyHookStorage $hook_set = null;
}
