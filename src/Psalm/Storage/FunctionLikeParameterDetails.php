<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\Type\Union;

/**
 * What few parameters have
 *
 * @api
 */
final class FunctionLikeParameterDetails
{
    use UnserializeMemoryUsageSuppressionTrait;

    public int $sinks = 0;

    /**
     * The sinks of the values of the array given to the parameter, but not of its keys
     * (`@psalm-taint-sink <taint-type> $param[*]`)
     */
    public int $value_sinks = 0;

    /**
     * The sinks of the values under literal keys of the array given to the parameter, by key
     * (`@psalm-taint-sink <taint-type> $param['key']`): a value under another known key doesn't reach them
     *
     * @var array<array-key, int>
     */
    public array $key_sinks = [];

    /**
     * The taints the value the body of the function-like gets in the parameter is a source of (`@psalm-taint-source`)
     *
     * @internal
     */
    public int $taint_source_types = 0;

    /**
     * The type the docblock gives to the whole array of a variadic parameter, if it only has int keys
     * (`@param list<string> $args`)
     *
     * @internal
     */
    public ?string $int_keyed_docblock_type = null;

    /**
     * @var list<AttributeStorage>
     */
    public array $attributes = [];

    public ?Union $out_type = null;

    public ?Union $closure_this_type = null;
}
