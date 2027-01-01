<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Override;
use Psalm\CodeLocation;
use Psalm\Exception\CircularReferenceException;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\Codebase\ConstantTypeResolver;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TString;

/**
 * @psalm-immutable
 * @api
 */
final class EnumCaseStorage implements HasAttributesInterface
{
    use PackedPropertiesCompat;
    use UnserializeMemoryUsageSuppressionTrait;

    public const DEPRECATED = 1 << 0;

    /** The constants above that hold */
    public int $flags;

    /**
     * @param list<AttributeStorage> $attributes
     * @psalm-mutation-free
     */
    public function __construct(
        public TLiteralString|TLiteralInt|UnresolvedConstantComponent|null $value,
        public CodeLocation $stmt_location,
        bool $deprecated = false,
        public array $attributes = [],
        /**
         * The taints of its value (`@psalm-taint-source`)
         */
        public int $taint_source_types = 0,
        /**
         * The type of a value that is an int or a string whose content isn't known, such as `PHP_VERSION_ID`
         *
         * @var 'int'|'string'|null
         */
        public ?string $non_literal_value_type = null,
    ) {
        $this->flags = $deprecated ? self::DEPRECATED : 0;
    }

    public function getValue(ClassLikes $classlikes): TLiteralInt|TLiteralString|null
    {
        try {
            return $this->resolveValue($classlikes);
        } catch (CircularReferenceException) {
            return null;
        }
    }

    /**
     * The type of the value: a literal, an int or a string whose content isn't known, or mixed when it has none
     */
    public function getValueType(ClassLikes $classlikes): TLiteralInt|TLiteralString|TInt|TString|TMixed
    {
        try {
            return $this->resolveValueType($classlikes) ?? new TMixed();
        } catch (CircularReferenceException) {
            return new TMixed();
        }
    }

    /**
     * @throws CircularReferenceException when the value refers back to this case
     */
    public function resolveValue(ClassLikes $classlikes): TLiteralInt|TLiteralString|null
    {
        $value_type = $this->resolveValueType($classlikes);

        return $value_type instanceof TLiteralInt || $value_type instanceof TLiteralString ? $value_type : null;
    }

    /**
     * The type of the value, null when it has none: a constant that is undefined, from a file that is not scanned, or
     * not an int or a string
     *
     * @throws CircularReferenceException when the value refers back to this case
     */
    public function resolveValueType(ClassLikes $classlikes): TLiteralInt|TLiteralString|TInt|TString|null
    {
        if (!$this->value instanceof UnresolvedConstantComponent) {
            return $this->value ?? match ($this->non_literal_value_type) {
                'int' => new TInt(),
                'string' => new TString(),
                default => null,
            };
        }

        $type = ConstantTypeResolver::resolveUnion($classlikes, $this->value);

        return match (true) {
            $type->isSingleIntLiteral() => $type->getSingleIntLiteral(),
            $type->isSingleStringLiteral() => $type->getSingleStringLiteral(),
            $type->isInt() => new TInt(),
            $type->isString() => new TString(),
            default => null,
        };
    }

    /**
     * @return list<AttributeStorage>
     * @psalm-mutation-free
     */
    #[Override]
    public function getAttributeStorages(): array
    {
        return $this->attributes;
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
}
