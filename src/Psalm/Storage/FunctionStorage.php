<?php

declare(strict_types=1);

namespace Psalm\Storage;

/**
 * @api
 */
final class FunctionStorage extends FunctionLikeStorage
{
    use UnserializeMemoryUsageSuppressionTrait;
    /** @var array<string, bool> */
    public array $byref_uses = [];

    /**
     * Of a closure: the variables of the enclosing scope it captures, by `use` or as an arrow function, and
     * `this` unless it is static
     *
     * @internal
     * @var array<string, true>
     */
    public array $captured_vars = [];

    /**
     * Of a closure: the class-like it is written in
     *
     * @internal
     */
    public ?string $defining_fqcln = null;

    /**
     * How what the function returns starts, for the names of the keyed stores (see StringStartScanner)
     *
     * @internal
     */
    public ?string $return_string_start = null;

    /**
     * Of a closure: the properties of `$this` its body assigns (see MethodStorage::$this_property_mutations)
     *
     * @internal
     * @var ?array<string, bool>
     */
    public ?array $this_property_mutations = null;

    /**
     * Of a closure: the methods of `$this` its body calls, by lowercase name
     *
     * @internal
     * @var array<lowercase-string, true>
     */
    public array $this_method_calls = [];

}
