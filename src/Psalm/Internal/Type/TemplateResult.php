<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Internal\Codebase\Methods;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;

use function array_replace_recursive;
use function count;
use function str_starts_with;

/**
 * This class captures the result of running Psalm's argument analysis with
 * regard to generic parameters.
 *
 * It captures upper and lower bounds for parameters. Mostly we just care about
 * lower bounds — those are captured when calling a function that expects a
 * non-callable templated argument.
 *
 * Upper bounds are found in callable parameter types. Given a parameter type
 * `callable(T1): void` and an argument typed as `callable(int): void`, `int` will
 * be added as an _upper_ bound for the template param `T1`. This only applies to
 * parameters — given a parameter type `callable(): T2` and an argument typed as
 * `callable(): string`, `string` will be added as a _lower_ bound for the template
 * param `T2`.
 *
 * @internal
 */
final class TemplateResult
{
    /**
     * What the call or comparison infers each template is at least, unrelated to the lower bound a template is declared
     * with ({@see ClassLikeStorage::$type_template_lower_bounds}), which the inference adds to it
     *
     * @var array<string, array<string, non-empty-list<TemplateBound>>>
     */
    public array $lower_bounds = [];

    /**
     * The lower bounds found again, which are not recorded twice, after the name and defining class of their template
     *
     * @var list<array{string, string, TemplateBound}>
     */
    public array $repeated_lower_bounds = [];

    /**
     * @var array<string, array<string, TemplateBound>>
     */
    public array $upper_bounds = [];

    /**
     * The templates whose lower bounds CallAnalyzer::checkTemplateResult() found incompatible (template name =>
     * defining class => true)
     *
     * @var array<string, array<string, true>>
     */
    public array $conflicting_templates = [];

    /**
     * If set to true then we shouldn't update the template bounds
     */
    public bool $readonly = false;

    /** Declared return type of the callable whose arguments are being inferred. */
    public ?Union $conditional_return_context = null;

    /**
     * The templates of the called function that are the type of a single parameter, by the template generated for that
     * parameter: `T` for the `@param T $value` of `($value is null ? never : T)`, if nothing else gives `T` a type
     *
     * @var array<string, array<string, string>>
     */
    public array $templates_of_one_param = [];

    /**
     * The bindings are in the caller's terms (the type arguments of the receiver of a call, or bounds inferred from
     * the arguments): they replace the templates of the declared parameter types, even in code of the receiver's
     * class, and their own templates are not replaced again. The argument types stay rigid.
     */
    public bool $of_receiver = false;

    /**
     * In the caller's terms: a bound with these class templates replaced names the caller's ones
     *
     * @var array<string, array<string, Union>>
     */
    public array $receiver_bindings = [];

    /**
     * The class a `new` expression constructs, or a static call names: its templates stand for the type arguments
     * of that call, even in code of that class, where they are otherwise the types of the object the code runs for
     */
    public ?string $constructed_class = null;

    /**
     * @var list<Union>
     */
    public array $upper_bounds_unintersectable_types = [];

    /**
     * The class templates the receiver bound to a `*`, a `covariant` or a `contravariant` argument (template name =>
     * defining class => `true`, or TypeArgumentProjection::Covariant for a `covariant` one, which is read as the type
     * it holds), see markStarBindings(). A template of a class the receiver extends that stands for a type wrapping
     * them (`Getter<Box<T>>`) has that type as it is read from the receiver, with the `*`, as the value.
     *
     * @var array<string, array<string, true|TypeArgumentProjection|Union>>
     */
    public array $star_bindings = [];

    /**
     * What a template of star_bindings is where the types are replaced as inputs (a parameter, an assigned value),
     * when not `never`: the `X` of a `contravariant X`, or a type wrapping a template bound to a `*` with `never` for
     * the `*`
     *
     * @var array<string, array<string, Union>>
     */
    public array $star_input_bounds = [];

    /**
     * The templates bound by a class-string that doesn't name one class (`class-string<Node>` of a class that isn't
     * final, `class-string<T>`, `A::class|B::class`, a `string`): the class is some unknown one within the bound
     * (template name => defining class => true). The class of a variable (`get_class($node)`) is known for that
     * variable: its id is kept instead of `true`.
     *
     * @var array<string, array<string, true|string>>
     */
    public array $unknown_class_bindings = [];

    /**
     * Whether the types are replaced as inputs: a template bound to a `*` is `never` there, as no value is known to
     * be of the unknown type. It is flipped inside the parameters of a callable.
     */
    public bool $star_input = false;

    /**
     * Whether only the templates bound to a `*` are replaced, the others being bound after it (see getStarInputs())
     */
    public bool $star_marks_only = false;

    /**
     * Whether the types are replaced for a receiver (a bound mixin) rather than for what is read from one: a covariant
     * argument filled by a template bound to a `*` stays a `*`, as the methods of the receiver take arguments too
     */
    public bool $star_receiver = false;

    /**
     * `static` of the call when it is known before the arguments are analyzed (a template receiver or a forwarding call
     * has none) and whether it is final: the arguments are checked, and the return type is expanded, with them
     */
    public string|TNamedObject|null $static_class_type = null;

    public bool $static_class_is_final = false;

    /**
     * `static` of a call in a trait on the class using it (see CallAnalyzer::isStaticOfTraitUser()), which is not a
     * $static_class_type: the arguments are still checked with its type arguments, and the conditional return types
     * are decided with it, as the closures written in the trait take it for `static`
     */
    public ?TNamedObject $trait_user_static_type = null;

    /**
     * The class the called method appears in (the class using it, for a method of a trait): `self` in its template
     * bounds, which is not the class of the caller
     */
    public ?string $self_class = null;

    /**
     * @param array<string, array<string, Union>> $template_types
     * @param array<string, array<string, Union>> $lower_bounds
     * @psalm-mutation-free
     */
    public function __construct(public array $template_types, array $lower_bounds)
    {
        foreach ($lower_bounds as $key1 => $boundSet) {
            foreach ($boundSet as $key2 => $bound) {
                $this->lower_bounds[$key1][$key2] = [new TemplateBound($bound)];
            }
        }
    }

    /**
     * Binds the templates of the ancestors of a class to what it extends them with, through the classes in between:
     * the replacement of a template that is intersected with (`Countable&T`) isn't replaced in turn
     *
     * @param array<string, array<string, Union>> $extended_params see ClassLikeStorage::$template_extended_params
     * @psalm-external-mutation-free
     */
    public static function fromExtendedParams(array $extended_params): self
    {
        $lower_bounds = [];

        foreach ($extended_params as $template_class => $type_map) {
            foreach ($type_map as $template_name => $extended_type) {
                $lower_bounds[$template_name][$template_class] = $extended_type->hasTemplate()
                    ? TypeCombiner::combine(Methods::getExtendedTemplatedTypes(
                        new TTemplateParam($template_name, Type::getMixed(), $template_class),
                        $extended_params,
                    ))
                    : $extended_type;
            }
        }

        return new self([], $lower_bounds);
    }

    /**
     * Whether the bindings are those of another object than the one code of $class runs for: the receiver of a
     * call or the object a `new` of $class constructs
     *
     * @psalm-mutation-free
     */
    public function isForAnotherObject(string $class): bool
    {
        return $this->of_receiver || $this->constructed_class === $class;
    }

    /**
     * @param array<string, array<string, Union>> $method_template_types
     * @return array<string, array<string, Union>>
     */
    public function bindReceiverTemplatesInBounds(array $method_template_types, Codebase $codebase): array
    {
        foreach ($method_template_types as $template_name => $type_map) {
            foreach ($type_map as $defining_id => $bound) {
                $method_template_types[$template_name][$defining_id] = $this->bindReceiverTemplates($bound, $codebase);
            }
        }

        return $method_template_types;
    }

    public function bindReceiverTemplates(Union $bound, Codebase $codebase): Union
    {
        if ($this->receiver_bindings === []) {
            return $bound;
        }

        return TemplateInferredTypeReplacer::replace($bound, new self([], $this->receiver_bindings), $codebase);
    }

    /**
     * @psalm-mutation-free
     */
    public function boundHasReceiverBindings(TTemplateParam $template): bool
    {
        return $this->receiver_bindings !== [] && str_starts_with($template->defining_class, 'fn-');
    }

    /**
     * Marks the class templates the receiver bound to a `*`, a `covariant` or a `contravariant` argument, for what is
     * read from and written to the receiver
     *
     * @param array<string, array<string, true|TypeArgumentProjection|Union>> $star_templates see star_bindings
     * @param array<string, array<string, Union>> $input_bounds see star_input_bounds
     * @psalm-capabilities read-props|write-this-props
     */
    public function markStarBindings(array $star_templates, array $input_bounds = []): void
    {
        $this->star_bindings = array_replace_recursive($this->star_bindings, $star_templates);
        $this->star_input_bounds = array_replace_recursive($this->star_input_bounds, $input_bounds);
    }

    /**
     * Marks the template of a class-string parameter as bound to an unknown class
     *
     * @param list<Atomic> $class_strings the types of the argument
     * @psalm-capabilities read-props|write-this-props
     */
    public function markUnknownClassBinding(TTemplateParamClass $template, array $class_strings): void
    {
        $class = count($class_strings) === 1 && $class_strings[0] instanceof TDependentGetClass
            ? $class_strings[0]->typeof
            : true;

        $bound_class = $this->unknown_class_bindings[$template->param_name][$template->defining_class] ?? $class;

        $this->unknown_class_bindings[$template->param_name][$template->defining_class]
            = $bound_class === $class ? $class : true;
    }

    /**
     * Puts back upper bounds saved before a replacement, unsetting those that were absent (null)
     *
     * @param array<string, array<string, ?TemplateBound>> $upper_bounds
     * @psalm-capabilities read-props|write-this-props
     */
    public function restoreUpperBounds(array $upper_bounds): void
    {
        foreach ($upper_bounds as $template_name => $bounds_by_class) {
            foreach ($bounds_by_class as $defining_class => $upper_bound) {
                if ($upper_bound === null) {
                    unset($this->upper_bounds[$template_name][$defining_class]);
                } else {
                    $this->upper_bounds[$template_name][$defining_class] = $upper_bound;
                }
            }
        }
    }

    /**
     * The lower bounds for replacing the templates of what is read from the receiver: a template of a class it
     * extends that stands for a type wrapping a template bound to a `*` is that type with the `*` in it. For what is
     * written to the receiver, every template bound to a `*` is `never` (or the type wrapping it with `never` in it).
     *
     * @return array<string, array<string, non-empty-list<TemplateBound>>>
     * @psalm-mutation-free
     */
    public function getLowerBounds(): array
    {
        $lower_bounds = $this->lower_bounds;

        foreach ($this->star_bindings as $template_name => $defining_classes) {
            foreach ($defining_classes as $defining_class => $star_type) {
                if ($this->star_input) {
                    $lower_bounds[$template_name][$defining_class] = [new TemplateBound(
                        $this->getStarInputBound($template_name, $defining_class),
                    )];
                } elseif ($star_type instanceof Union) {
                    $lower_bounds[$template_name][$defining_class] = [new TemplateBound($star_type)];
                }
            }
        }

        return $lower_bounds;
    }

    /**
     * Whether a template is bound to a `*` where the types are replaced as inputs
     *
     * @psalm-mutation-free
     */
    public function isStarInput(string $template_name, string $defining_class): bool
    {
        return $this->star_input && isset($this->star_bindings[$template_name][$defining_class]);
    }

    /**
     * Whether the receiver bound a template to a type argument that is not known
     *
     * @param bool $with_contravariant whether a `contravariant` argument counts
     * @psalm-mutation-free
     */
    public function isBoundToUnknownType(TTemplateParam $template, bool $with_contravariant): bool
    {
        $binding = $this->star_bindings[$template->param_name][$template->defining_class] ?? null;

        // a template standing for a type that wraps one has input bounds too
        return $binding !== null
            && ($with_contravariant
                || $binding !== true
                || !isset($this->star_input_bounds[$template->param_name][$template->defining_class]));
    }

    /**
     * What a template bound to a `*` is where the types are replaced as inputs
     *
     * @psalm-mutation-free
     */
    public function getStarInputBound(string $template_name, string $defining_class): Union
    {
        return $this->star_input_bounds[$template_name][$defining_class] ?? Type::getNever();
    }

    /**
     * Only the star marks of this result, for replacing the templates of the types of a parameter
     *
     * @psalm-capabilities read-props
     */
    public function getStarInputs(): self
    {
        $instance = new self([], []);
        $instance->markStarBindings($this->star_bindings, $this->star_input_bounds);
        $instance->star_input = true;
        $instance->star_marks_only = true;

        return $instance;
    }

    /**
     * This result for the other side of a type: the parameters of a callable are inputs of what is an output (the
     * closure of a getter takes what the getter returns as its argument), and the other way round
     *
     * @psalm-capabilities read-props
     */
    public function flipStarPosition(): self
    {
        return $this->withStarPosition(!$this->star_input);
    }

    /**
     * This result for the types of a parameter or of an assigned value (`$input`) or of what is read
     *
     * @psalm-capabilities read-props
     */
    public function withStarPosition(bool $input): self
    {
        if ($this->star_bindings === [] || $this->star_input === $input) {
            return $this;
        }

        $instance = clone $this;
        $instance->star_input = $input;

        return $instance;
    }

    /**
     * Adds the bounds of the templates that have none yet: templates of the same name, of a class and a method, are
     * different ones
     *
     * @param array<string, array<string, non-empty-list<TemplateBound>>> $lower_bounds
     * @psalm-capabilities read-props|write-this-props
     */
    public function addMissingLowerBounds(array $lower_bounds): void
    {
        foreach ($lower_bounds as $template_name => $bounds_by_class) {
            $this->lower_bounds[$template_name] = ($this->lower_bounds[$template_name] ?? []) + $bounds_by_class;
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    public function merge(TemplateResult $result): TemplateResult
    {
        if ($result === $this) {
            return $this;
        }

        $instance = clone $this;
        /** @var array<string, array<string, non-empty-list<TemplateBound>>> $lower_bounds */
        $lower_bounds = array_replace_recursive($instance->lower_bounds, $result->lower_bounds);
        $instance->lower_bounds = $lower_bounds;
        $instance->template_types = [...$instance->template_types, ...$result->template_types];
        $instance->star_bindings = array_replace_recursive($instance->star_bindings, $result->star_bindings);
        $instance->star_input_bounds = array_replace_recursive(
            $instance->star_input_bounds,
            $result->star_input_bounds,
        );

        $instance->static_class_type = $result->static_class_type;
        $instance->static_class_is_final = $result->static_class_is_final;
        $instance->trait_user_static_type = $result->trait_user_static_type;
        $instance->self_class = $result->self_class;

        return $instance;
    }
}
