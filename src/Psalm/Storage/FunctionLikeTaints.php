<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\Type\Union;

/**
 * What the annotations of a function-like say of taints, for the few that say something
 *
 * @api
 */
final class FunctionLikeTaints
{
    use UnserializeMemoryUsageSuppressionTrait;

    public int $taint_source_types = 0;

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
}
