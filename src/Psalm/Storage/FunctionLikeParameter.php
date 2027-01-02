<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Override;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\Codebase\ConstantTypeResolver;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;
use Psalm\Type\Union;

/**
 * @api
 */
final class FunctionLikeParameter implements HasAttributesInterface, TypeNode
{
    use CustomMetadataTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    public bool $has_docblock_type = false;

    public ?CodeLocation $signature_type_location = null;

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
     * Whether `@psalm-taint-sink` names the parameter, `@psalm-taint-sink none $param` included: its sinks then replace
     * those of the parameter of the method it implements or overrides
     */
    public bool $declares_sinks = false;

    /**
     * The taints the value the body of the function-like gets in the parameter is a source of (`@psalm-taint-source`)
     *
     * @internal
     */
    public int $taint_source_types = 0;

    public bool $assert_untainted = false;

    /**
     * The taints `@psalm-assert-untainted <taint-type> $param` says the argument can't hold once the call returns
     * (all of them where $assert_untainted)
     */
    public int $untainted_taints = 0;

    public bool $type_inferred = false;

    public bool $expect_variable = false;

    public bool $promoted_property = false;

    /**
     * Whether the docblock in front of the parameter has `@deprecated`. That of a promoted one is about its property.
     */
    public bool $deprecated = false;

    /**
     * Whether the function-like may still hold the reference of a by-reference parameter once it has returned
     * (`$this->foo = &$foo`): what the caller then assigns to its variable is written there too
     */
    public bool $may_keep_reference = false;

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

    public ?string $description = null;

    // declared apart from the constructor, as a promoted property has no default for __serialize() to leave out
    public bool $by_ref = false;

    public ?Union $type = null;

    public ?Union $signature_type = null;

    public ?CodeLocation $location = null;

    public ?CodeLocation $type_location = null;

    public bool $is_optional = true;

    public bool $is_nullable = false;

    public bool $is_variadic = false;

    /**
     * Whether the docblock describes the parameter of a method whose native signature has none
     *
     * @internal
     */
    public bool $is_docblock_only = false;

    public Union|UnresolvedConstantComponent|null $default_type = null;

    public ?Union $out_type = null;

    public ?Union $closure_this_type = null;

    /**
     * @param string $name parameter name, without the "$" prefix
     * @psalm-mutation-free
     */
    public function __construct(
        public string $name,
        bool $by_ref,
        ?Union $type = null,
        ?Union $signature_type = null,
        ?CodeLocation $location = null,
        ?CodeLocation $type_location = null,
        bool $is_optional = true,
        bool $is_nullable = false,
        bool $is_variadic = false,
        Union|UnresolvedConstantComponent|null $default_type = null,
        ?Union $out_type = null,
        ?Union $closure_this_type = null,
    ) {
        $this->by_ref = $by_ref;
        $this->type = $type;
        $this->signature_type = $signature_type;
        $this->location = $location;
        $this->type_location = $type_location;
        $this->signature_type_location = $type_location;
        $this->is_optional = $is_optional;
        $this->is_nullable = $is_nullable;
        $this->is_variadic = $is_variadic;
        $this->default_type = $default_type;
        $this->out_type = $out_type;
        $this->closure_this_type = $closure_this_type;
    }

    /**
     * The type of the default value, once the constants it names are known
     *
     * @internal
     */
    public function resolveDefaultType(ClassLikes $classlikes, ?StatementsAnalyzer $statements_analyzer): ?Union
    {
        return $this->default_type instanceof UnresolvedConstantComponent
            ? ConstantTypeResolver::resolveUnion($classlikes, $this->default_type, $statements_analyzer)
            : $this->default_type;
    }

    /** @psalm-mutation-free */
    public function getId(): string
    {
        return ($this->type ? $this->type->getId() : 'mixed')
            . ($this->is_variadic ? '...' : ($this->is_optional ? '=' : ''));
    }

    /** @psalm-mutation-free */
    public function setType(Union $type): self
    {
        if ($this->type === $type) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->type = $type;
        return $cloned;
    }

    /** @psalm-mutation-free */
    public function setOutType(Union $out_type): self
    {
        if ($this->out_type === $out_type) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->out_type = $out_type;
        return $cloned;
    }

    /**
     * @internal Should only be used by the MutableTypeVisitor.
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function visit(TypeVisitor $visitor): bool
    {
        if ($this->type && !$visitor->traverse($this->type)) {
            return false;
        }
        if ($this->signature_type && !$visitor->traverse($this->signature_type)) {
            return false;
        }
        if ($this->out_type && !$visitor->traverse($this->out_type)) {
            return false;
        }
        if ($this->closure_this_type && !$visitor->traverse($this->closure_this_type)) {
            return false;
        }
        if ($this->default_type instanceof Union && !$visitor->traverse($this->default_type)) {
            return false;
        }

        return true;
    }

    /**
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingAnyTypeHint
     */
    #[Override]
    public static function visitMutable(MutableTypeVisitor $visitor, &$node, bool $cloned): bool
    {
        foreach (['type', 'signature_type', 'out_type', 'closure_this_type', 'default_type'] as $key) {
            if (!$node->{$key} instanceof Union) {
                continue;
            }

            $value = $node->{$key};
            $value_orig = $value;
            $result = $visitor->traverse($value);
            if ($value !== $value_orig) {
                if (!$cloned) {
                    $node = clone $node;
                    $cloned = true;
                }
                $node->{$key} = $value;
            }

            if (!$result) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     * @return list<AttributeStorage>
     */
    #[Override]
    public function getAttributeStorages(): array
    {
        return $this->attributes;
    }
}
