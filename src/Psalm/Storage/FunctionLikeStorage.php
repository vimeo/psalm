<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Override;
use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Internal\Codebase\TypeTemplateLowerBounds;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Issue\CodeIssue;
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
    use UnserializeMemoryUsageSuppressionTrait;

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

    /**
     * The signatures of the `@psalm-overload` tags, in the order of the docblock
     *
     * @var list<MethodStorage>
     */
    public array $overloads = [];

    public ?Union $return_type = null;

    public ?CodeLocation $return_type_location = null;

    public ?Union $signature_return_type = null;

    public bool $has_tentative_return_type = false;

    public ?CodeLocation $signature_return_type_location = null;

    public ?string $cased_name = null;

    /**
     * @var array<int, string>
     */
    public array $suppressed_issues = [];

    /**
     * The subset of $suppressed_issues written in this function-like's own docblock, keyed by the
     * char offset of the issue name. Plugins append to $suppressed_issues, never to this, so only
     * these entries have a source location to report as unused.
     *
     * @var array<int, string>
     */
    public array $docblock_suppressed_issues = [];

    public ?bool $deprecated = null;

    /**
     * @var list<non-empty-string>
     */
    public array $internal = [];

    public bool $variadic = false;

    public bool $returns_by_ref = false;

    public ?int $required_param_count = null;

    /**
     * @var array<string, Union>
     */
    public array $defined_constants = [];

    /**
     * The globals the body binds with `global` or writes through `$GLOBALS['name']`, by variable id
     *
     * @var array<string, bool>
     */
    public array $global_variables = [];

    /**
     * The function-likes the body calls by name, whose bodies may write globals too (see
     * GlobalAnalyzer::getGlobalsWrittenBy()): lowercase function ids, and `fq_class_name::method_name` method ids
     *
     * @var array<lowercase-string, true>
     */
    public array $called_function_like_ids = [];

    /**
     * @var array<string, Union>
     */
    public array $global_types = [];

    /**
     * @var array<string, DocblockTypeLocation>
     */
    public array $global_type_locations = [];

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
     * What each template with a default (`@template T of Bound = Default`) is when a call does not infer it, the
     * earlier templates of the function-like and those of its class standing for what they are at the call.
     *
     * @var array<string, Union>
     */
    public array $template_defaults = [];

    /**
     * Whether `$template_types` was inferred for a closure from a generic callable expectation.
     *
     * @internal
     */
    public bool $template_types_inferred = false;

    /**
     * Where each template default is, for the issues about it.
     *
     * @var array<string, CodeLocation>
     */
    public array $template_default_locations = [];

    /**
     * The lower bound of each template that has one (`@template T super Cat`), as declared: what a call infers for the
     * template includes it, and a value of it fits the template in the function-like. The analysis reads the lower
     * bounds expanded, from the codebase's index of them.
     *
     * @see TypeTemplateLowerBounds
     * @see TemplateResult::$lower_bounds for the types a call infers for templates, unrelated
     * @var array<string, Union>
     */
    public array $type_template_lower_bounds = [];

    /**
     * @var array<int, Possibilities>
     */
    public array $assertions = [];

    /**
     * @var array<int, Possibilities>
     */
    public array $if_true_assertions = [];

    /**
     * @var array<int, Possibilities>
     */
    public array $if_false_assertions = [];

    /**
     * The taints `@psalm-assert-untainted-if-true` says the arguments can't carry where the call returns true: kept
     * apart from the type assertions, which are inherited by position and negated where it returns false
     *
     * @var list<Possibilities>
     */
    public array $if_true_taint_assertions = [];

    /**
     * The taints `@psalm-assert-untainted-if-false` says the arguments can't carry where the call returns false
     *
     * @var list<Possibilities>
     */
    public array $if_false_taint_assertions = [];

    public bool $has_visitor_issues = false;

    /**
     * @var list<CodeIssue>
     */
    public array $docblock_issues = [];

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

        foreach ($this->throws as $exception_name => $_) {
            if (!isset($this->throw_intersections[$exception_name])) {
                $groups[] = [$exception_name];

                continue;
            }

            if (isset($this->throws_alone[$exception_name])) {
                $groups[$exception_name] = [$exception_name];
            }

            foreach ($this->throw_intersections[$exception_name] as $other_members) {
                $group = [$exception_name, ...$other_members];
                $sorted_group = $group;
                sort($sorted_group);

                // the group is stored under each of its classes
                $groups[implode('&', $sorted_group)] ??= $group;
            }
        }

        return array_values($groups);
    }

    public bool $has_yield = false;

    /** Whether the body hands objects to other code, with Fiber::suspend() or through a generator or a fiber */
    public bool $hands_over_objects = false;

    /** Whether what it hands over may be `$this`, or held by it */
    public bool $hands_over_this = false;

    public ?string $return_type_description = null;

    /**
     * @var array<string, CodeLocation>
     */
    public array $unused_docblock_parameters = [];

    public bool $has_undertyped_native_parameters = false;

    public bool $is_static = false;

    /**
     * The properties of the objects its parameters (and, of a closure, its captured variables) hold that the body
     * writes, by variable name: true when it assigns the property itself, false when it only writes items or
     * properties of what it holds. Of a method, `this` has those that the closures it passes to a call write.
     *
     * @var array<string, array<string, bool>>
     */
    public array $param_property_mutations = [];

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

    public bool $has_mutations_annotation = false;

    /**
     * A `@psalm-capabilities` value that names imported type aliases, resolved into
     * {@see self::$capabilities} by the populator once every class is scanned.
     */
    public ?Union $capabilities_type = null;

    /**
     * The capabilities a call requires depending on its arguments (`@psalm-capabilities ($id is null ? io : pure)`),
     * each a conditional over parameters: a call requires the branch its arguments select (see
     * CallPurityResolver::getOwnCapabilities()). {@see self::$capabilities} includes every branch: it is what the
     * body may do, and what is required where there is no call to select one.
     *
     * @var list<Union>
     */
    public array $conditional_capabilities = [];

    /**
     * The capabilities declared besides {@see self::$conditional_capabilities}, which a call requires whatever its
     * arguments
     *
     * @var CapabilitySet
     */
    public int $unconditional_capabilities = Capabilities::ALL;

    /**
     * Names of the templates (function-level or class-level) this function-like inherits
     * its purity from (`@psalm-purity-from-template T`): purity templates declared with
     * `@psalm-purity-template`, or type templates bound to a closure/callable type. The
     * capabilities a call needs are {@see self::$capabilities} plus those of the closures
     * the templates are bound to at that call.
     *
     * @var list<string>
     */
    public array $purity_from_templates = [];

    /**
     * Whether the return value of this function/method must be used by callers.
     *
     * Set when the function-like is annotated with PHP 8.5's `#[\NoDiscard]` attribute.
     * When true, Psalm reports the return value being discarded at a call site
     * independently of purity and the find-unused-variables setting.
     */
    public bool $no_discard = false;

    /**
     * The `analysis_php_version_id` at which this native function/method became available, if it
     * comes from a version-specific stub or carries an `@since x.y` tag (e.g. 8_05_00). Used to
     * report it as undefined when analysing an older PHP version without a polyfill, while still
     * keeping its stubbed signature for analysis. Null when unversioned/user-defined.
     */
    public ?int $since_php_version_id = null;

    /**
     * Whether or not the function output is dependent solely on input - a function can be
     * impure but still have this property (e.g. var_export). Useful for taint analysis.
     */
    public bool $specialize_call = false;

    /**
     * Whether the function-like returns an object nothing else holds (`@psalm-return-fresh`): its callers may
     * mutate it as freely as an object they create with `new`. Each return statement is checked.
     */
    public bool $returns_fresh = false;

    /**
     * Whether the function-like only runs from the command line (`@psalm-cli-only`): what it prints goes to a
     * terminal, not to an HTML response
     */
    public bool $cli_only = false;

    /**
     * Whether the function-like is a builtin, declared by Psalm's stubs or built from the call map: it has no body,
     * so the taints of each of its calls flow as its declaration says (see TaintFlowGraph::isCallSpecialized()).
     */
    public bool $builtin = false;

    public int $taint_source_types = 0;

    /**
     * `@psalm-taint-source none`: a method that isn't a source of the taints the methods it implements or overrides are
     * sources of, and neither are the methods overriding it that have no `@psalm-taint-source` of their own
     */
    public bool $no_taint_source = false;

    /**
     * The taints of the sources under keys of what the function-like returns, the keys outermost first:
     * `@psalm-taint-source input return['key']`
     *
     * @var list<array{non-empty-list<string>, int}>
     */
    public array $taint_source_keys = [];

    /**
     * The taints added to what the function-like returns: those `@psalm-taint-unescape` adds back to what flows into
     * it, and {@see self::$returned_taints}
     */
    public int $added_taints = 0;

    /**
     * The taints AddTaints handlers add to the expressions the function-like returns: its calls are a source of them
     */
    public int $returned_taints = 0;

    public int $removed_taints = 0;

    /**
     * @var array<Union>
     */
    public array $conditionally_removed_taints = [];

    /**
     * `@psalm-taint-sink (<conditional>) $param`: the offset of the parameter, and the conditional type of the taints
     * it is a sink of, which each call resolves with its arguments
     *
     * @var list<array{param: int, type: Union}>
     */
    public array $conditional_taint_sinks = [];

    /**
     * `@psalm-taint-source (<conditional>)`: the conditional types of the taints of what the function-like returns,
     * which each call resolves with its arguments
     *
     * @var list<Union>
     */
    public array $conditional_taint_sources = [];

    /**
     * @var array<int, string>
     */
    public array $return_source_params = [];

    /**
     * The path type of the flow from the object a method is called on to what it returns:
     * `@psalm-flow ($this) -> return`
     */
    public ?string $return_source_this = null;

    /**
     * The path types of the flows from what the callables given to these parameters return to what the function-like
     * returns, by parameter offset: `@psalm-flow ($compute()) -> return`
     *
     * @var array<int, string>
     */
    public array $return_source_callable_params = [];

    /**
     * The path types of the flows from arguments to the arguments the callables given to a parameter are called with,
     * by the offset of that parameter, then of the parameter given them: `@psalm-flow ($subject) -> $callback()`
     *
     * @var array<int, array<int, string>>
     */
    public array $callable_param_argument_sources = [];

    /**
     * The path types of the flows from what the callables given to a parameter return to the arguments the callables
     * given to a parameter are called with, by the offset of that parameter, then of the parameter given the callables
     * returning them: `@psalm-flow ($callback()) -> $callback()`
     *
     * @var array<int, array<int, string>>
     */
    public array $callable_param_argument_callable_sources = [];

    /**
     * The path types of the flows from the object a method is called on to the arguments the callables given to a
     * parameter are called with, by the offset of that parameter: `@psalm-flow ($this) -> $callback()`
     *
     * @var array<int, string>
     */
    public array $callable_param_argument_this_sources = [];

    /**
     * The flows of arguments into keyed stores: `@psalm-flow ($value) -> Store::$data[$key]`. `key` is the offset of
     * the parameter giving the key (a list of keys with `is_list`), null for any key; `params` are those whose
     * arguments are stored, `callable_params` those whose callables' results are (`($compute()) -> ...`).
     * `is_late_bound` for a store of `static`, the store of the class the method is called on.
     *
     * @var list<array{
     *     store: string,
     *     key: ?int,
     *     is_list: bool,
     *     params: list<int>,
     *     callable_params: list<int>,
     *     path_type: string,
     *     is_late_bound: bool,
     * }>
     */
    public array $taint_store_writes = [];

    /**
     * The flows out of keyed stores into what the function-like returns: `@psalm-flow Store::$data[$key] -> return`
     *
     * @var list<array{
     *     store: string,
     *     key: ?int,
     *     is_list: bool,
     *     path_type: string,
     *     is_late_bound: bool,
     *     callable_param: ?int,
     * }>
     */
    public array $taint_store_reads = [];

    /**
     * What a call of the function-like stores in the database and reads from it: `@psalm-database-query $sql $params`,
     * ... (see DatabaseTaints), with parameters as offsets
     *
     * @var list<array{
     *     0: 'query'|'prepare'|'execute'|'bind'|'insert'|'update'|'select'|'fetch'|'bind_result',
     *     sql?: int,
     *     params?: int,
     *     statement?: int,
     *     name?: int,
     *     key?: int,
     *     value?: int,
     *     values?: int,
     *     base?: int,
     *     table?: int,
     *     data?: int,
     *     from?: int,
     *     result?: 'result'|'rows'|'value'|'column'|'any_value'|'any_column'|'value_or_row'|'none',
     *     optional_first?: int,
     *     readonly?: true,
     * }>
     */
    public array $database_calls = [];

    /**
     * The flows of arguments into a property of the object a method is called on:
     * `@psalm-flow ($value) -> $this->$name`. `name` is the offset of the parameter giving the name of the property,
     * null for any property; `params` are those whose arguments are set.
     *
     * @var list<array{name: ?int, params: list<int>, path_type: string}>
     */
    public array $taint_property_writes = [];

    /**
     * The flows out of a property of the object a method is called on into what it returns:
     * `@psalm-flow $this->$name -> return`
     *
     * @var list<array{name: ?int, path_type: string}>
     */
    public array $taint_property_reads = [];

    /**
     * The flows of arrays given to a method into the properties of the object it is called on that their keys name:
     * `@psalm-flow ($values) -> $this->{key}`. Each is the offsets of the parameters whose arguments are set.
     *
     * @var list<list<int>>
     */
    public array $taint_keyed_property_writes = [];

    /**
     * Whether a method returns the properties of the object it is called on under their names:
     * `@psalm-flow $this->{key} -> return[key]`
     */
    public bool $taint_keyed_property_read = false;

    /**
     * The flows of arguments into a property of the object a method is called on that the annotation names, or into
     * an element of it: `@psalm-flow ($value) -> $this->data`, `($value) -> $this->data[$key]`,
     * `($value) -> $this->data[*]`. `element` is the offset of the parameter giving the key of the element, `*` for any
     * element, null for the property itself; `params` are those whose arguments are set.
     *
     * @var list<array{property: string, element: int|'*'|null, params: list<int>, path_type: string}>
     */
    public array $taint_named_property_writes = [];

    /**
     * The flows out of a property of the object a method is called on that the annotation names, or out of an element
     * of it, into what the method returns: `@psalm-flow $this->data -> return`, `$this->data[$key] -> return`,
     * `$this->data[*] -> return`
     *
     * @var list<array{property: string, element: int|'*'|null, path_type: string}>
     */
    public array $taint_named_property_reads = [];

    /**
     * Whether the property writes above set the copy of the object a method is called on that it returns, not the
     * object: `@psalm-flow ($value) -> return->$name`. The call returns what its body does, with what its flows say.
     */
    public bool $taint_property_writes_into_return = false;

    /** How the arguments can be passed */
    public ?NamedArguments $named_arguments = null;

    /**
     * @var list<AttributeStorage>
     */
    public array $attributes = [];

    /**
     * @var list<array{fqn: non-empty-string, params: array<int>, return: bool}>|null
     */
    public ?array $proxy_calls = [];

    public ?string $description = null;

    public bool $public_api = false;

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
        $real_variadic = $last_param !== null && $last_param->is_variadic ? $last_param : null;

        // what the real parameter at the same position declares for the arguments, not their types
        foreach ($variant->params as $position => $overload_param) {
            $real_param = $this->params[$position] ?? $real_variadic;

            if ($real_param === null) {
                continue;
            }

            $overload_param = clone $overload_param;
            $overload_param->sinks |= $real_param->sinks;
            $overload_param->value_sinks |= $real_param->value_sinks;
            foreach ($real_param->key_sinks as $key => $taints) {
                $overload_param->key_sinks[$key] = ($overload_param->key_sinks[$key] ?? 0) | $taints;
            }
            $overload_param->assert_untainted = $overload_param->assert_untainted || $real_param->assert_untainted;
            $overload_param->untainted_taints |= $real_param->untainted_taints;
            $overload_param->by_ref = $real_param->by_ref;
            $overload_param->may_keep_reference = $real_param->may_keep_reference;
            $overload_param->out_type ??= $real_param->by_ref ? $real_param->out_type : null;
            $overload_param->closure_this_type ??= $real_param->closure_this_type;

            $variant->params[$position] = $overload_param;
        }

        $variant->param_lookup = $overload->param_lookup;
        $variant->required_param_count = $overload->required_param_count;
        $variant->return_type = $overload->return_type ?? $this->return_type;
        $variant->return_type_location = $overload->return_type === null
            ? $this->return_type_location
            : $overload->return_type_location;
        $variant->template_types = $overload->template_types ?? $this->template_types;
        $variant->overloads = [];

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

        foreach ($this->purity_from_templates as $template_name) {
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
        return $this->named_arguments !== NamedArguments::NOT_ALLOWED;
    }

    /**
     * Whether the argument of the parameter must be passed by name, per `@arguments-by-name` or
     * `@optional-arguments-by-name`
     *
     * @psalm-mutation-free
     */
    public function requiresNamedArgument(FunctionLikeParameter $param): bool
    {
        return !$param->is_variadic
            && ($this->named_arguments === NamedArguments::REQUIRED
                || ($this->named_arguments === NamedArguments::REQUIRED_FOR_OPTIONAL && $param->is_optional));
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
                static fn(FunctionLikeParameter $param): string =>
                    (string) ($param->type ?: 'mixed') . ' $' . $param->name,
                $this->params,
            ),
        ) .  ') : ' . (string) ($this->return_type ?: 'mixed');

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
        return $this->attributes;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function __toString(): string
    {
        return $this->getCompletionSignature();
    }
}
