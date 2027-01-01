<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Override;
use Psalm\CodeLocation;
use Psalm\Type\Union;
use Stringable;

use function array_column;
use function array_fill_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function sort;

/**
 * @api
 * @psalm-import-type CapabilitySet from Capabilities
 */
abstract class FunctionLikeStorage implements HasAttributesInterface, Stringable
{
    use CustomMetadataTrait;
    use PackedPropertiesCompat;
    use UnserializeMemoryUsageSuppressionTrait;

    public const HAS_TENTATIVE_RETURN_TYPE = 1 << 0;

    public const VARIADIC = 1 << 1;

    public const RETURNS_BY_REF = 1 << 2;

    /**
     * Whether `$template_types` was inferred for a closure from a generic callable expectation.
     */
    public const TEMPLATE_TYPES_INFERRED = 1 << 3;

    public const HAS_VISITOR_ISSUES = 1 << 4;

    public const HAS_YIELD = 1 << 5;

    /** Whether the body hands objects to other code, with Fiber::suspend() or through a generator or a fiber */
    public const HANDS_OVER_OBJECTS = 1 << 6;

    /** Whether what it hands over may be `$this`, or held by it */
    public const HANDS_OVER_THIS = 1 << 7;

    public const HAS_UNDERTYPED_NATIVE_PARAMETERS = 1 << 8;

    public const IS_STATIC = 1 << 9;

    public const HAS_MUTATIONS_ANNOTATION = 1 << 10;

    /**
     * Whether the return value of this function/method must be used by callers.
     *
     * Set when the function-like is annotated with PHP 8.5's `#[\NoDiscard]` attribute.
     * When true, Psalm reports the return value being discarded at a call site
     * independently of purity and the find-unused-variables setting.
     */
    public const NO_DISCARD = 1 << 11;

    /**
     * Whether or not the function output is dependent solely on input - a function can be
     * impure but still have this property (e.g. var_export). Useful for taint analysis.
     */
    public const SPECIALIZE_CALL = 1 << 12;

    /**
     * Whether the function-like returns an object nothing else holds (`@psalm-return-fresh`): its callers may
     * mutate it as freely as an object they create with `new`. Each return statement is checked.
     */
    public const RETURNS_FRESH = 1 << 13;

    /**
     * Whether the function-like only runs from the command line (`@psalm-cli-only`): what it prints goes to a
     * terminal, not to an HTML response
     */
    public const CLI_ONLY = 1 << 14;

    /**
     * Whether the function-like is a builtin, declared by Psalm's stubs or built from the call map: it has no body,
     * so the taints of each of its calls flow as its declaration says (see TaintFlowGraph::isCallSpecialized()).
     */
    public const BUILTIN = 1 << 15;

    /**
     * `@psalm-taint-source none`: a method that isn't a source of the taints the methods it implements or overrides are
     * sources of, and neither are the methods overriding it that have no `@psalm-taint-source` of their own
     */
    public const NO_TAINT_SOURCE = 1 << 16;

    /**
     * Whether a method returns the properties of the object it is called on under their names:
     * `@psalm-flow $this->{key} -> return[key]`
     */
    public const TAINT_KEYED_PROPERTY_READ = 1 << 17;

    /**
     * Whether the property writes above set the copy of the object a method is called on that it returns, not the
     * object: `@psalm-flow ($value) -> return->$name`. The call returns what its body does, with what its flows say.
     */
    public const TAINT_PROPERTY_WRITES_INTO_RETURN = 1 << 18;

    public const PUBLIC_API = 1 << 19;

    public const FINAL = 1 << 20;

    public const FINAL_FROM_DOCBLOCK = 1 << 21;

    public const ABSTRACT = 1 << 22;

    /**
     * Whether the method is declared with a body that has no statement (comments aside)
     */
    public const HAS_EMPTY_BODY = 1 << 23;

    /**
     * Whether every call of the body itself (not of a closure in it) uses `new static`, set for a static method only
     */
    public const INSTANTIATES_STATIC = 1 << 24;

    public const OVERRIDDEN_DOWNSTREAM = 1 << 25;

    public const OVERRIDDEN_SOMEWHERE = 1 << 26;

    public const INHERITDOC = 1 << 27;

    public const HAS_DOCBLOCK_PARAM_TYPES = 1 << 28;

    public const HAS_DOCBLOCK_RETURN_TYPE = 1 << 29;

    /**
     * If true, we *assumed* this method is mutation free
     * by looking at its statements, NOT by looking at its docblock/annotations.
     */
    public const MUTATION_FREE_ASSUMED = 1 << 30;

    /**
     * Of a closure: whether its body changes nothing but properties of `$this` and local variables, except through
     * the methods of `$this` and the named functions it calls (see MethodStorage::$writes_only_this_properties)
     */
    public const WRITES_ONLY_THIS_PROPERTIES = 1 << 31;

    public const STUBBED = 1 << 32;

    public const PROBABLY_FLUENT = 1 << 33;

    /**
     * Whether the method always returns its receiver: it declares `@return $this`, or it can't be
     * overridden and every one of its returns is `return $this;`
     */
    public const RETURNS_THIS = 1 << 34;

    /**
     * Whether only command-line processes load the function (see ClassLikeStorage::CLI_ONLY_LOADED)
     */
    public const CLI_ONLY_LOADED = 1 << 35;

    /** The constants above that hold */
    public int $flags = 0;

    public ?FunctionLikeTaints $taints = null;

    public ?FunctionLikeThrows $thrown = null;

    public ?FunctionLikeDetails $details = null;

    public ?CodeLocation $location = null;

    public ?CodeLocation $stmt_location = null;

    /**
     * @psalm-readonly-allow-private-mutation
     * @var list<FunctionLikeParameter>
     */
    public array $params = [];

    /**
     * @psalm-readonly-allow-private-mutation
     * @var array<string, bool>
     */
    public array $param_lookup = [];

    public ?Union $return_type = null;

    public ?CodeLocation $return_type_location = null;

    public ?Union $signature_return_type = null;

    public ?CodeLocation $signature_return_type_location = null;

    public ?string $cased_name = null;

    public ?bool $deprecated = null;

    /**
     * @var list<non-empty-string>
     */
    public array $internal = [];

    public ?int $required_param_count = null;

    /**
     * The function-likes the body calls by name, whose bodies may write globals too (see
     * GlobalAnalyzer::getGlobalsWrittenBy()): lowercase function ids, and `fq_class_name::method_name` method ids
     *
     * @var array<lowercase-string, true>
     */
    public array $called_function_like_ids = [];

    /**
     * An array holding the class template "as" types.
     *
     * It's the de-facto list of all templates on a given class.
     *
     * The name of the template is the first key. The nested array is keyed by a unique
     * function identifier. This allows operations with the same-named template defined
     * across multiple classes and/or functions to not run into trouble.
     *
     * @var array<string, non-empty-array<string, Union>>|null
     */
    public ?array $template_types = null;

    /**
     * What the function declares as `@throws`, one entry per thrown type: a class alone, or the classes of an
     * intersection (`A&B`)
     *
     * @return list<list<string>>
     * @psalm-mutation-free
     */
    public function getThrowGroups(): array
    {
        $groups = [];

        foreach ($this->thrown?->throws ?? [] as $exception_name => $_) {
            if (!isset($this->thrown?->throw_intersections[$exception_name])) {
                $groups[] = [$exception_name];

                continue;
            }

            if (isset($this->thrown?->throws_alone[$exception_name])) {
                $groups[$exception_name] = [$exception_name];
            }

            foreach (($this->thrown?->throw_intersections ?? [])[$exception_name] as $other_members) {
                $group = [$exception_name, ...$other_members];
                $sorted_group = $group;
                sort($sorted_group);

                // the group is stored under each of its classes
                $groups[implode('&', $sorted_group)] ??= $group;
            }
        }

        return array_values($groups);
    }

    public ?string $return_type_description = null;

    /**
     * The calls the body passes its parameters to, which may write their properties: the parameter name (`this` for
     * `$this` passed by a method or a closure), the id of the function-like called (as in $called_function_like_ids,
     * `$param::method` for a method of a parameter, or `$this->property::method` for a method of a property of `$this`)
     * and the offset or name of the argument the parameter is, null when
     * the method is called on the parameter itself. When the argument is a property of the parameter, which the call
     * writes if it takes it by reference: the path of the property (`a`, or `a->b` for one of the object `a` holds),
     * and false if only an item of it is passed. The name of the parameter is `::` for a static property, and that of
     * the property is the one static_property_mutations records for it.
     *
     * @var list<array{string, lowercase-string, int|string|null, array{string, bool}|null}>
     */
    public array $param_calls = [];

    /**
     * The capabilities (side effects) this function-like may use: a bitmask of
     * {@see Capabilities} constants, {@see Capabilities::ALL} when unannotated.
     *
     * @var CapabilitySet
     */
    public int $capabilities = Capabilities::ALL;

    public ?string $description = null;

    /**
     * @psalm-mutation-free
     */
    public function isMutationFree(): bool
    {
        return Capabilities::allowsAnyOf(Capabilities::MUTATION_FREE, $this->capabilities);
    }

    /**
     * @psalm-mutation-free
     */
    public function isExternalMutationFree(): bool
    {
        return Capabilities::allowsAnyOf(Capabilities::EXTERNAL_MUTATION_FREE, $this->capabilities);
    }

    /**
     * This function-like called as one of its overloads: with the parameters and the return type of the overload
     *
     * @psalm-mutation-free
     */
    public function withOverload(self $overload): static
    {
        $variant = clone $this;
        $variant->params = $overload->params;

        $last_param = $this->params === [] ? null : $this->params[count($this->params) - 1];
        $real_variadic = $last_param !== null && $last_param->hasFlag(FunctionLikeParameter::IS_VARIADIC) ? $last_param : null;

        // what the real parameter at the same position declares for the arguments, not their types
        foreach ($variant->params as $position => $overload_param) {
            $real_param = $this->params[$position] ?? $real_variadic;

            if ($real_param === null) {
                continue;
            }

            $overload_param = clone $overload_param;
            $overload_param->setDetail('sinks', ($overload_param->details?->sinks ?? 0) | ($real_param->details?->sinks ?? 0));
            $overload_param->setDetail('value_sinks', ($overload_param->details?->value_sinks ?? 0) | ($real_param->details?->value_sinks ?? 0));
            foreach ($real_param->details?->key_sinks ?? [] as $key => $taints) {
                $overload_param->ownDetails()->key_sinks[$key] = ($overload_param->details?->key_sinks[$key] ?? 0) | $taints;
            }
            $overload_param->setFlag(FunctionLikeParameter::ASSERT_UNTAINTED, $overload_param->hasFlag(FunctionLikeParameter::ASSERT_UNTAINTED) || $real_param->hasFlag(FunctionLikeParameter::ASSERT_UNTAINTED));
            $overload_param->setFlag(FunctionLikeParameter::BY_REF, $real_param->hasFlag(FunctionLikeParameter::BY_REF));
            $overload_param->setFlag(FunctionLikeParameter::MAY_KEEP_REFERENCE, $real_param->hasFlag(FunctionLikeParameter::MAY_KEEP_REFERENCE));
            $overload_param->ownDetails()->out_type ??= $real_param->hasFlag(FunctionLikeParameter::BY_REF) ? $real_param->details?->out_type : null;
            $overload_param->ownDetails()->closure_this_type ??= $real_param->details?->closure_this_type;

            $variant->params[$position] = $overload_param;
        }

        $variant->param_lookup = $overload->param_lookup;
        $variant->required_param_count = $overload->required_param_count;
        $variant->return_type = $overload->return_type ?? $this->return_type;
        $variant->return_type_location = $overload->return_type === null
            ? $this->return_type_location
            : $overload->return_type_location;
        $variant->template_types = $overload->template_types ?? $this->template_types;
        $variant->setDetail('overloads', []);

        return $variant;
    }

    /**
     * The capabilities for inheritance/contract checks. For a function-like carrying
     * `@psalm-purity-from-template`, its purity is assumed to be the worst possible over the
     * referenced templates, i.e. their upper bounds. Without such annotations this is just
     * the declared {@see self::$capabilities}.
     *
     * @param array<string, non-empty-array<string, Union>> $class_template_types the templates of the
     *                                                                             containing class, if any
     * @return CapabilitySet
     * @psalm-mutation-free
     */
    public function getWorstCaseCapabilities(array $class_template_types = []): int
    {
        $capabilities = $this->capabilities;

        foreach ($this->details?->purity_from_templates ?? [] as $template_name) {
            $bounds = $this->template_types[$template_name] ?? $class_template_types[$template_name] ?? [];

            foreach ($bounds as $bound) {
                $capabilities |= Capabilities::fromType($bound);
            }
        }

        return $capabilities;
    }

    /**
     * @psalm-api
     * @psalm-mutation-free
     */
    public function isPure(): bool
    {
        return Capabilities::allowsAnyOf(Capabilities::NONE, $this->capabilities);
    }

    /**
     * @psalm-mutation-free
     */
    public function allowsNamedArguments(): bool
    {
        return $this->details?->named_arguments !== NamedArguments::NOT_ALLOWED;
    }

    /**
     * Whether the argument of the parameter must be passed by name, per `@arguments-by-name` or
     * `@optional-arguments-by-name`
     *
     * @psalm-mutation-free
     */
    public function requiresNamedArgument(FunctionLikeParameter $param): bool
    {
        return !$param->hasFlag(FunctionLikeParameter::IS_VARIADIC)
            && ($this->details?->named_arguments === NamedArguments::REQUIRED
                || ($this->details?->named_arguments === NamedArguments::REQUIRED_FOR_OPTIONAL && $param->hasFlag(FunctionLikeParameter::IS_OPTIONAL)));
    }

    /**
     * Used in the Language Server
     *
     * @psalm-mutation-free
     */
    public function getHoverMarkdown(): string
    {
        $params = count($this->params) > 0 ? "\n" . implode(
            ",\n",
            array_map(
                static function (FunctionLikeParameter $param): string {
                    $realType = $param->type ?: 'mixed';
                    return "    {$realType} \${$param->name}";
                },
                $this->params,
            ),
        ) . "\n" : '';
        $return_type = $this->return_type ?: 'mixed';

        return $this->withVisibility("function {$this->cased_name}({$params}): {$return_type}");
    }

    /**
     * @psalm-mutation-free
     */
    public function getCompletionSignature(): string
    {
        $symbol_text = 'function ' . $this->cased_name . '('   . implode(
            ',',
            array_map(
                static fn(FunctionLikeParameter $param): string => ($param->type ?: 'mixed') . ' $' . $param->name,
                $this->params,
            ),
        ) .  ') : ' . ($this->return_type ?: 'mixed');

        return $this->withVisibility($symbol_text);
    }

    /**
     * @psalm-mutation-free
     */
    private function withVisibility(string $symbol_text): string
    {
        return $this instanceof MethodStorage
            ? PropertyStorage::getVisibilityText($this->visibility) . ' ' . $symbol_text
            : $symbol_text;
    }

    /**
     * @internal
     * @psalm-mutation-free
     */
    public function getParamOffset(string $param_name): ?int
    {
        foreach ($this->params as $offset => $param) {
            if ($param->name === $param_name) {
                return $offset;
            }
        }

        return null;
    }

    /**
     * @internal
     * @param list<FunctionLikeParameter> $params
     * @psalm-external-mutation-free
     */
    public function setParams(array $params): void
    {
        $this->params = $params;
        $param_names = array_column($params, 'name');
        $this->param_lookup = array_fill_keys($param_names, true);
    }

    /**
     * @internal
     * @psalm-external-mutation-free
     */
    public function addParam(FunctionLikeParameter $param, ?bool $lookup_value = null): void
    {
        $this->params[] = $param;
        $this->param_lookup[$param->name] = $lookup_value ?? true;
    }

    /**
     * @return list<AttributeStorage>
     */
    #[Override]
    public function getAttributeStorages(): array
    {
        return $this->details?->attributes ?? [];
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function __toString(): string
    {
        return $this->getCompletionSignature();
    }

    /**
     * @param int $flag one of the constants of this class
     * @psalm-mutation-free
     */
    public function hasFlag(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }

    /**
     * @param int $flag one of the constants of this class
     * @psalm-external-mutation-free
     */
    public function setFlag(int $flag, bool $value): void
    {
        $this->flags = $value ? $this->flags | $flag : $this->flags & ~$flag;
    }

    /**
     * $taints, created if it isn't there yet: to write in it
     *
     * @psalm-external-mutation-free
     */
    public function ownTaints(): FunctionLikeTaints
    {
        return $this->taints ??= new FunctionLikeTaints();
    }

    /**
     * Writes a property of $taints, which stays null as long as all of them hold their defaults
     *
     * @psalm-external-mutation-free
     */
    public function setTaint(string $name, mixed $value): void
    {
        if ($this->taints === null) {
            static $defaults = null;
            $defaults ??= new FunctionLikeTaints();

            if ($defaults->{$name} === $value) {
                return;
            }
        }

        $this->ownTaints()->{$name} = $value;
    }

    /**
     * $thrown, created if it isn't there yet: to write in it
     *
     * @psalm-external-mutation-free
     */
    public function ownThrown(): FunctionLikeThrows
    {
        return $this->thrown ??= new FunctionLikeThrows();
    }

    /**
     * Writes a property of $thrown, which stays null as long as all of them hold their defaults
     *
     * @psalm-external-mutation-free
     */
    public function setThrown(string $name, mixed $value): void
    {
        if ($this->thrown === null) {
            static $defaults = null;
            $defaults ??= new FunctionLikeThrows();

            if ($defaults->{$name} === $value) {
                return;
            }
        }

        $this->ownThrown()->{$name} = $value;
    }

    /**
     * $details, created if it isn't there yet: to write in it
     *
     * @psalm-external-mutation-free
     */
    public function ownDetails(): FunctionLikeDetails
    {
        return $this->details ??= new FunctionLikeDetails();
    }

    /**
     * Writes a property of $details, which stays null as long as all of them hold their defaults
     *
     * @psalm-external-mutation-free
     */
    public function setDetail(string $name, mixed $value): void
    {
        if ($this->details === null) {
            static $defaults = null;
            $defaults ??= new FunctionLikeDetails();

            if ($defaults->{$name} === $value) {
                return;
            }
        }

        $this->ownDetails()->{$name} = $value;
    }

    public function __clone()
    {
        if ($this->taints !== null) {
            $this->taints = clone $this->taints;
        }

        if ($this->thrown !== null) {
            $this->thrown = clone $this->thrown;
        }

        if ($this->details !== null) {
            $this->details = clone $this->details;
        }
    }
}
