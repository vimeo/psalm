<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\Internal\MethodIdentifier;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

/**
 * The members only the docblock of a class-like gives it, for those that have some
 *
 * @api
 */
final class ClassLikeMagicMembers
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * The `@mixin T` the class declares, and those plugins add. Those of its traits and parent classes are not
     * included.
     *
     * @var TTemplateParam[]
     */
    public array $templatedMixins = [];

    /**
     * The named `@mixin`s the class declares, and those plugins add. Those of its traits and parent classes are not
     * included.
     *
     * @var list<TNamedObject>
     */
    public array $namedMixins = [];

    /**
     * The `@mixin`s the class declares, in declaration order: the same objects as in namedMixins and
     * templatedMixins, so getMixins() can tell them from those plugins added.
     *
     * @internal
     * @var list<TNamedObject|TTemplateParam>
     */
    public array $declaredMixins = [];

    /**
     * @deprecated Always empty; will be removed in psalm-plugin-api 0.5.0. Each mixin is bound in the context of the
     *     class declaring it.
     * @var array<lowercase-string, string>
     */
    public array $inheritedNamedMixinDeclaringClasses = [];

    /**
     * @deprecated Always empty; will be removed in psalm-plugin-api 0.5.0. The mixins of a mixin are looked up along
     *     with it.
     * @var list<TNamedObject>
     */
    public array $transitiveNamedMixins = [];

    /**
     * @deprecated Never set or read; will be removed in psalm-plugin-api 0.5.0. Each mixin is bound in the context
     *     of the class declaring it.
     */
    public ?string $mixin_declaring_fqcln = null;

    public ?bool $sealed_properties = null;

    public ?bool $sealed_methods = null;

    /**
     * @var array<lowercase-string, MethodStorage>
     */
    public array $pseudo_methods = [];

    /**
     * @var array<lowercase-string, MethodStorage>
     */
    public array $pseudo_static_methods = [];

    /**
     * Every `@method` of a name declared more than once, in the order of the docblock
     *
     * @var array<lowercase-string, non-empty-list<MethodStorage>>
     */
    public array $pseudo_method_overloads = [];

    /**
     * Same as $pseudo_method_overloads, for the static `@method`s
     *
     * @var array<lowercase-string, non-empty-list<MethodStorage>>
     */
    public array $pseudo_static_method_overloads = [];

    /**
     * Maps pseudo method names to the original declaring method identifier
     * The key is the method name in lowercase, and the value is the original `MethodIdentifier` instance
     *
     * This property contains all pseudo methods declared on ancestors.
     *
     * @var array<lowercase-string, MethodIdentifier>
     */
    public array $declaring_pseudo_method_ids = [];

    /**
     * Same as $declaring_pseudo_method_ids, but for static pseudo methods
     *
     * @var array<lowercase-string, MethodIdentifier>
     */
    public array $declaring_pseudo_static_method_ids = [];

    /**
     * @var array<string, Union>
     */
    public array $pseudo_property_set_types = [];

    /**
     * @var array<string, Union>
     */
    public array $pseudo_property_get_types = [];

    /**
     * The names (`$name`) of the `@property` and `@property-write` tags in the docblock of the class itself, not
     * inherited or used
     *
     * @var array<string, true>
     */
    public array $declared_pseudo_property_set_names = [];

    /**
     * The names (`$name`) of the `@property` and `@property-read` tags in the docblock of the class itself, not
     * inherited or used
     *
     * @var array<string, true>
     */
    public array $declared_pseudo_property_get_names = [];
}
