<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\CodeLocation;
use Psalm\Type\Union;

/**
 * What few methods have
 *
 * @api
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class MethodDetails
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * The properties a constructor without a purity annotation assigns, if it only does that and was given what
     * that needs (see FunctionLikeNodeScanner::applyTrivialConstructorCapabilities())
     *
     * @var list<string>|null
     */
    public ?array $trivial_constructor_properties = null;

    /**
     * The properties of `$this` the body uses, if it uses nothing else of the object nor calls a static method: null if
     * it may, or if the method isn't named as one of dictionaries/InternalTaintObjectFlowMap.php
     *
     * @var ?list<string>
     */
    public ?array $only_this_properties_used = null;

    /**
     * The docblock return types of the methods it overrides, by method id, with the templates it declares again with
     * the same names (see MethodSignatureInheritor)
     *
     * @var array<string, Union>
     */
    public array $inherited_return_types = [];

    /**
     * Of the properties of `$this` whose items, or properties of what they hold, the body writes, what it writes: by
     * property name, the path of properties under it (`''` for its own items, `'a->b'` for `$this->p->a->b`), true
     * when it assigns what the path leads to, false when it only writes items of it
     *
     * @var array<string, array<string, bool>>
     */
    public array $this_property_item_mutations = [];

    /**
     * What the method declares itself, when it takes parameter types from the methods it overrides (see
     * MethodSignatureInheritor): its parameters, templates and assertions
     */
    public ?MethodStorage $own_signature = null;

    /** @var CapabilitySet */
    public int $containing_class_capabilities = Capabilities::ALL;

    public ?Union $self_out_type = null;

    public ?CodeLocation $self_out_type_location = null;

    public ?Union $if_this_is_type = null;

    /**
     * The docblock return type if `$this` is one member of its union, as in `?$this`. The method must return its
     * receiver for an object only that member accepts; callers still see `static`, so `$returns_this` stays false.
     */
    public ?string $this_member_return_type = null;

    /**
     * The docblock return type if it is conditional with `$this` as a branch, each `$this` replaced by a template
     * standing for the receiver. A call selecting that branch returns its receiver.
     */
    public ?Union $conditional_this_return_type = null;

    /** The docblock return type `$conditional_this_return_type` is parsed from */
    public ?string $conditional_this_docblock_return_type = null;
}
