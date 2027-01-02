<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\CodeLocation;
use Psalm\Type\Union;

/**
 * @internal
 */
final class TemplateBound
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public Union $type,
        /**
         * This is the depth at which the template appears in a given type.
         *
         * In the type Foo<T, Bar<T, array<T>>> the type T appears at three different depths.
         *
         * The shallowest-appearance of the template takes prominence when inferring the type of T.
         */
        public int $appearance_depth = 0,
        /**
         * The argument offset where this template was set
         *
         * In the type Foo<T, string, T> the type appears at argument offsets 0 and 2
         */
        public ?int $arg_offset = null,
        /**
         * When non-null, indicates an equality template bound (vs a lower or upper bound)
         */
        public ?string $equality_bound_classlike = null,
        /**
         * Where the bound was recorded, when it constrains a type variable
         */
        public ?CodeLocation $pos = null,
    ) {
        // an object that holds a number typed `mixed` may be given any other value
        $this->type = $type->forgetMixedNumber();
    }

    /**
     * Whether the bound is a value an argument gave, which leaves the template open to any wider type: an invariant
     * argument (`Box<T>`) pins it, and one that didn't bind it says nothing about it
     *
     * @psalm-mutation-free
     */
    public function isFromValue(): bool
    {
        return $this->arg_offset !== null
            && $this->equality_bound_classlike === null
            && !$this->from_constraint_fallback;
    }

    /**
     * Records where the bound was put on a type variable, for the issues raised against it
     *
     * @param array<string> $suppressed_issues
     * @psalm-external-mutation-free
     */
    public function recordAt(?CodeLocation $pos, array $suppressed_issues, int $recorded_order): void
    {
        $this->pos = $pos;
        $this->suppressed_issues = $suppressed_issues;
        $this->recorded_order = $recorded_order;
    }

    /**
     * True for a lower bound that another alternative of the same union binds deeper (the `list{1}` a bare `T` takes
     * beside the `1` of `iterable<T>`): it only counts if the deeper one says nothing
     */
    public bool $has_deeper_alternative = false;

    /**
     * True for a lower bound that only mirrors an invariant argument's upper
     * bound (e.g. `Box<`_0>` passed to `Box<string>`): a requirement, not a
     * value the variable holds, so reconciliation ignores it as content.
     */
    public bool $from_invariant_argument_mirror = false;

    /**
     * True for an upper bound on a type that is only a part of a union
     * (`T|null` given as a `Dog|null`): the bound leaves open which of the
     * parts hold what, so it never says exactly what the type is.
     */
    public bool $from_union_part = false;

    /**
     * True for an upper bound imposed by an invariant type argument: the
     * variable is required to be that type (`Box<`_0>` passed to
     * `Box<string>`), not just to fit it.
     */
    public bool $from_invariant_argument = false;

    /**
     * True for an upper bound the construction or the call imposed on the type
     * variable of its object: the parameter of a callback, a class-string, the
     * constraint of the template of the called function.
     */
    public bool $from_constructor_argument = false;

    /**
     * True for an upper bound imposed by an argument position. Failures against
     * it are reported at the call site, not the construction site.
     */
    public bool $from_argument_requirement = false;

    /**
     * True for a lower bound recorded by a value passed as an argument
     * (`$storage[$o] = $v` passes `$v` to offsetSet()).
     */
    public bool $from_argument_value = false;

    /**
     * Whether the type holds a type variable, once it is known
     */
    public ?bool $has_type_variable = null;

    /**
     * The id of the property (`Box::$value`) whose assignment recorded this
     * lower bound; null for bounds recorded elsewhere.
     */
    public ?string $property_value_id = null;

    /**
     * When the place that recorded this bound on a type variable was first
     * reached in the function-like (0 for construction-site bounds): of two
     * conflicting bounds, the later one is where the conflict is reported.
     */
    public int $recorded_order = 0;

    /**
     * True for a lower bound that is only the template's own constraint,
     * standing in for an argument that did not bind the template (it was
     * rejected, and reported, as invalid): a placeholder shape, not a value
     * the template is known to hold, so reconciliation does not check it.
     */
    public bool $from_constraint_fallback = false;

    /**
     * The default as declared, for the constraint fallback that is the default of a template the call did not infer.
     * Unlike another fallback, the template may take this type: a default contains the template's lower bound. One
     * naming other templates (`@template U = T`) is resolved again once the call joins their lower bounds.
     */
    public ?Union $default = null;

    /**
     * True for a constraint fallback for an argument that only matched parts of the parameter type not naming the
     * template (`null` for `(callable(): T)|null`): it says nothing about the template, unlike a bare `callable` or
     * generic object, which infers the constraint. A template with only such lower bounds is unbound.
     */
    public bool $from_template_free_argument = false;

    /**
     * True for such a fallback if the argument is omitted or `null`: the call has no value of the template to return
     * instead of one of another type
     */
    public bool $is_missing = false;

    /**
     * True for such a fallback if only what the missing callback returns, or the missing iterable holds, is of the
     * template: the call has no value of it, whatever its bound
     */
    public bool $has_no_value = false;

    /**
     * True for a lower bound that is what a by-reference argument held before the call, if the other types of the
     * parameter take it (`null` for `T|null`): it only counts if the other bounds say nothing
     */
    public bool $from_replaceable_value = false;

    /**
     * True for an upper bound imposed by a declared return type on a returned
     * value.
     */
    public bool $from_return_requirement = false;

    /**
     * The id of the property (`Foo::$bar`) whose declared type imposed this
     * upper bound on an assigned value; null for bounds recorded elsewhere.
     */
    public ?string $property_requirement_id = null;

    /**
     * The issues suppressed where this bound was recorded, when it constrains
     * a type variable: an issue raised against the bound at reconciliation
     * honours them like the eagerly reported issue would have.
     *
     * @var array<string>
     */
    public array $suppressed_issues = [];

    /**
     * True for a bound merged from several arms of a union container that all
     * matched the same input (`Foo<`_0>` against `Foo<int>|Foo<string>`): the
     * arms are alternatives the value need only satisfy one of, so the merged
     * bound is the union of the arm bounds and is never an equality bound.
     */
    public bool $from_union_alternatives = false;
}
