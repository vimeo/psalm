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
    use PackedPropertiesCompat;
    use UnserializeMemoryUsageSuppressionTrait;

    public const HAS_DOCBLOCK_TYPE = 1 << 0;

    /**
     * Whether `@psalm-taint-sink` names the parameter, `@psalm-taint-sink none $param` included: its sinks then replace
     * those of the parameter of the method it implements or overrides
     */
    public const DECLARES_SINKS = 1 << 1;

    public const ASSERT_UNTAINTED = 1 << 2;

    public const TYPE_INFERRED = 1 << 3;

    public const EXPECT_VARIABLE = 1 << 4;

    public const PROMOTED_PROPERTY = 1 << 5;

    /**
     * Whether the docblock in front of the parameter has `@deprecated`. That of a promoted one is about its property.
     */
    public const DEPRECATED = 1 << 6;

    /**
     * Whether the function-like may still hold the reference of a by-reference parameter once it has returned
     * (`$this->foo = &$foo`): what the caller then assigns to its variable is written there too
     */
    public const MAY_KEEP_REFERENCE = 1 << 7;

    public const BY_REF = 1 << 8;

    public const IS_OPTIONAL = 1 << 9;

    public const IS_NULLABLE = 1 << 10;

    public const IS_VARIADIC = 1 << 11;

    /**
     * Whether the docblock describes the parameter of a method whose native signature has none
     */
    public const IS_DOCBLOCK_ONLY = 1 << 12;

    /** The constants above that hold */
    public int $flags = self::IS_OPTIONAL;

    public ?FunctionLikeParameterDetails $details = null;

    public ?CodeLocation $signature_type_location = null;

    public ?string $description = null;

    public ?Union $type = null;

    public ?Union $signature_type = null;

    public ?CodeLocation $location = null;

    public ?CodeLocation $type_location = null;

    public Union|UnresolvedConstantComponent|null $default_type = null;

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
        $this->flags = ($by_ref ? self::BY_REF : 0)
            | ($is_optional ? self::IS_OPTIONAL : 0)
            | ($is_nullable ? self::IS_NULLABLE : 0)
            | ($is_variadic ? self::IS_VARIADIC : 0);
        $this->type = $type;
        $this->signature_type = $signature_type;
        $this->location = $location;
        $this->type_location = $type_location;
        $this->signature_type_location = $type_location;
        $this->default_type = $default_type;

        if ($out_type !== null || $closure_this_type !== null) {
            $details = $this->ownDetails();
            $details->out_type = $out_type;
            $details->closure_this_type = $closure_this_type;
        }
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
            . ($this->hasFlag(self::IS_VARIADIC) ? '...' : ($this->hasFlag(self::IS_OPTIONAL) ? '=' : ''));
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
        if ($this->details?->out_type === $out_type) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->setDetail('out_type', $out_type);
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
        if ($this->details?->out_type && !$visitor->traverse($this->details?->out_type)) {
            return false;
        }
        if ($this->details?->closure_this_type && !$visitor->traverse($this->details?->closure_this_type)) {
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
            $is_detail = $key === 'out_type' || $key === 'closure_this_type';
            $value = $is_detail ? $node->details?->{$key} : $node->{$key};

            if (!$value instanceof Union) {
                continue;
            }

            $value_orig = $value;
            $result = $visitor->traverse($value);
            if ($value !== $value_orig) {
                if (!$cloned) {
                    $node = clone $node;
                    $cloned = true;
                }

                if ($is_detail) {
                    $node->ownDetails()->{$key} = $value;
                } else {
                    $node->{$key} = $value;
                }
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
        return $this->details?->attributes ?? [];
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
     * $details, created if it isn't there yet: to write in it
     *
     * @psalm-external-mutation-free
     */
    public function ownDetails(): FunctionLikeParameterDetails
    {
        return $this->details ??= new FunctionLikeParameterDetails();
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
            $defaults ??= new FunctionLikeParameterDetails();

            if ($defaults->{$name} === $value) {
                return;
            }
        }

        $this->ownDetails()->{$name} = $value;
    }

    public function __clone()
    {
        if ($this->details !== null) {
            $this->details = clone $this->details;
        }
    }
}
