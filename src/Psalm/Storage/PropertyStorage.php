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
    use UnserializeMemoryUsageSuppressionTrait;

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

    /**
     * Whether the property is declared `final`, either explicitly or implicitly
     * (properties declared `private(set)` are implicitly final).
     */
    public bool $is_final = false;

    /**
     * Whether the property is declared `abstract`
     */
    public bool $is_abstract = false;

    public ?CodeLocation $location = null;

    public ?CodeLocation $stmt_location = null;

    public ?CodeLocation $type_location = null;

    public ?CodeLocation $signature_type_location = null;

    public ?Union $type = null;

    public ?Union $signature_type = null;

    /**
     * The taints a read of the property is a source of (`@psalm-taint-source`)
     *
     * @internal
     */
    public int $taint_source_types = 0;

    /**
     * `@psalm-taint-source none`: a read of the property isn't a source of what the property it overrides or implements
     * is a source of
     *
     * @internal
     */
    public bool $no_taint_source = false;

    /**
     * Whether $type comes from the property's own docblock
     *
     * @internal
     */
    public bool $has_docblock_type = false;

    /**
     * Whether $type is the docblock type of the overridden property, this one having none
     *
     * @internal
     */
    public bool $inherited_type = false;

    /**
     * The type the property has from its own declaration, when $type is inherited
     *
     * @internal
     */
    public ?Union $own_type = null;

    public ?Union $suggested_type = null;

    public bool $has_default = false;

    /**
     * The default value when it is a literal, written the same way for the same value for PHP (`===`)
     */
    public ?string $literal_default = null;

    /**
     * Whether the running PHP declares a native type of the property of a reflected builtin class that isn't recorded,
     * as the PHP version analysed is older
     */
    public bool $has_unrecorded_signature_type = false;

    public bool $deprecated = false;

    /**
     * The `analysis_php_version_id` at which this property became available (from its own `@since`
     * tag). Null unless explicitly versioned; the owning class's
     * {@see ClassLikeStorage::$since_php_version_id} applies otherwise.
     */
    public ?int $since_php_version_id = null;

    public bool $readonly = false;

    /**
     * Declared readonly, or in a readonly class
     *
     * @internal
     */
    public bool $native_readonly = false;

    /** Natively readonly with a declared default: from PHP 8.6 the default is its initialising assignment */
    public bool $readonly_default = false;

    /**
     * Natively readonly and declared `public(set)`: any scope may initialise it
     *
     * @internal
     */
    public bool $readonly_public_set = false;

    /**
     * Whether or not to allow mutation by internal methods
     */
    public bool $allow_private_mutation = false;

    /**
     * @var list<non-empty-string>
     */
    public array $internal = [];

    public ?string $getter_method = null;

    public bool $is_promoted = false;

    /**
     * @var list<AttributeStorage>
     */
    public array $attributes = [];

    /**
     * @var array<int, string>
     */
    public array $suppressed_issues = [];

    public ?string $description = null;

    public ?PropertyHookStorage $hook_get = null;
    public ?PropertyHookStorage $hook_set = null;

    /**
     * A hooked property with no value of its own: none of its hooks reads or writes it
     */
    public bool $is_virtual = false;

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
     * @param ClassLikeAnalyzer::VISIBILITY_* $visibility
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
        return $this->attributes;
    }
}
