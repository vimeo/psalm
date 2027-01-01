<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Override;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Type\Union;

/**
 * @api
 */
final class PropertyStorage implements HasAttributesInterface
{
    use CustomMetadataTrait;
    use PackedPropertiesCompat;
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * Whether the property is declared `final`, either explicitly or implicitly
     * (properties declared `private(set)` are implicitly final).
     */
    public const IS_FINAL = 1 << 0;

    /**
     * Whether the property is declared `abstract`
     */
    public const IS_ABSTRACT = 1 << 1;

    /**
     * Whether $type comes from the property's own docblock
     *
     * @internal
     */
    public const HAS_DOCBLOCK_TYPE = 1 << 2;

    /**
     * Whether $type is the docblock type of the overridden property, this one having none
     *
     * @internal
     */
    public const INHERITED_TYPE = 1 << 3;

    public const HAS_DEFAULT = 1 << 4;

    /**
     * Whether the running PHP declares a native type of the property of a reflected builtin class that isn't recorded,
     * as the PHP version analysed is older
     */
    public const HAS_UNRECORDED_SIGNATURE_TYPE = 1 << 5;

    public const DEPRECATED = 1 << 6;

    public const READONLY = 1 << 7;

    /**
     * Declared readonly, or in a readonly class
     *
     * @internal
     */
    public const NATIVE_READONLY = 1 << 8;

    /** Natively readonly with a declared default: from PHP 8.6 the default is its initialising assignment */
    public const READONLY_DEFAULT = 1 << 9;

    /**
     * Natively readonly and declared `public(set)`: any scope may initialise it
     *
     * @internal
     */
    public const READONLY_PUBLIC_SET = 1 << 10;

    /**
     * Whether or not to allow mutation by internal methods
     */
    public const ALLOW_PRIVATE_MUTATION = 1 << 11;

    public const IS_PROMOTED = 1 << 12;

    /**
     * A hooked property with no value of its own: none of its hooks reads or writes it
     */
    public const IS_VIRTUAL = 1 << 13;

    /** The constants above that hold */
    public int $flags = 0;

    public ?PropertyDetails $details = null;

    public ?bool $is_static = null;

    /**
     * @var ClassLikeAnalyzer::VISIBILITY_*
     */
    public int $visibility = ClassLikeAnalyzer::VISIBILITY_PUBLIC;

    /**
     * The visibility required to write to the property (PHP 8.4 asymmetric visibility).
     *
     * Always at least as restrictive as $visibility. Equal to $visibility when no
     * explicit set visibility (e.g. `private(set)`) was declared.
     *
     * @var ClassLikeAnalyzer::VISIBILITY_*
     */
    public int $set_visibility = ClassLikeAnalyzer::VISIBILITY_PUBLIC;

    public ?CodeLocation $location = null;

    public ?CodeLocation $stmt_location = null;

    public ?CodeLocation $type_location = null;

    public ?CodeLocation $signature_type_location = null;

    public ?Union $type = null;

    public ?Union $signature_type = null;

    /**
     * The default value when it is a literal, written the same way for the same value for PHP (`===`)
     */
    public ?string $literal_default = null;

    /**
     * @var list<non-empty-string>
     */
    public array $internal = [];

    public ?string $getter_method = null;

    public ?string $description = null;

    /**
     * @psalm-mutation-free
     */
    public function getInfo(): string
    {
        $visibility_text = self::getVisibilityText($this->visibility);

        if ($this->set_visibility !== $this->visibility) {
            $visibility_text .= ' ' . self::getVisibilityText($this->set_visibility) . '(set)';
        }

        return $visibility_text . ' ' . ($this->type ? $this->type->getId() : 'mixed');
    }

    /**
     * @param int $visibility one of the ClassLikeAnalyzer::VISIBILITY_* constants
     * @psalm-pure
     */
    public static function getVisibilityText(int $visibility): string
    {
        return match ($visibility) {
            ClassLikeAnalyzer::VISIBILITY_PRIVATE => 'private',
            ClassLikeAnalyzer::VISIBILITY_PROTECTED => 'protected',
            default => 'public',
        };
    }

    /**
     * @psalm-capabilities read-props
     */
    public function hasAsymmetricVisibility(): bool
    {
        return $this->set_visibility !== $this->visibility;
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
    public function ownDetails(): PropertyDetails
    {
        return $this->details ??= new PropertyDetails();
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
            $defaults ??= new PropertyDetails();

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
