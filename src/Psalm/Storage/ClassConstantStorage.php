<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Override;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\PhpVisitor\Reflector\ExpressionResolver;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;

use function array_values;

/**
 * @psalm-immutable
 * @api
 */
final class ClassConstantStorage implements HasAttributesInterface
{
    /** @psalm-suppress MutableDependency Mutable by design */
    use CustomMetadataTrait;
    use ImmutableNonCloneableTrait;
    use PackedPropertiesCompat;
    use UnserializeMemoryUsageSuppressionTrait;

    public const DEPRECATED = 1 << 0;

    public const FINAL = 1 << 1;

    /** The constants above that hold */
    public readonly int $flags;

    /** Null if all of its properties hold their defaults */
    public readonly ?ClassConstantDetails $details;

    /**
     * @param ClassLikeAnalyzer::VISIBILITY_* $visibility
     * @param list<AttributeStorage> $attributes
     * @param array<int, string> $suppressed_issues
     * @param list<array{string, string}> $value_constants
     * @psalm-mutation-free
     */
    public function __construct(
        /**
         * The type from an annotation, or the inferred type if no annotation exists.
         */
        public ?Union $type,
        /**
         * The type inferred from the value.
         */
        public ?Union $inferred_type,
        public readonly int $visibility,
        public readonly ?CodeLocation $location,
        public readonly ?CodeLocation $type_location = null,
        public readonly ?CodeLocation $stmt_location = null,
        bool $deprecated = false,
        bool $final = false,
        public readonly ?UnresolvedConstantComponent $unresolved_node = null,
        array $attributes = [],
        array $suppressed_issues = [],
        public readonly ?string $description = null,
        ?int $since_php_version_id = null,
        ?Union $signature_type = null,
        int $taint_source_types = 0,
        array $value_constants = [],
    ) {
        $this->flags = ($deprecated ? self::DEPRECATED : 0) | ($final ? self::FINAL : 0);
        $this->details = $attributes === []
            && $suppressed_issues === []
            && $since_php_version_id === null
            && $signature_type === null
            && $taint_source_types === 0
            && $value_constants === []
            ? null
            : new ClassConstantDetails(
                $attributes,
                $suppressed_issues,
                $since_php_version_id,
                $signature_type,
                $taint_source_types,
                $value_constants,
            );
    }

    /**
     * @psalm-mutation-free
     */
    public function withTaintSources(int $taints): self
    {
        return new self(
            $this->type,
            $this->inferred_type,
            $this->visibility,
            $this->location,
            $this->type_location,
            $this->stmt_location,
            $this->hasFlag(self::DEPRECATED),
            $this->hasFlag(self::FINAL),
            $this->unresolved_node,
            $this->details?->attributes ?? [],
            $this->details?->suppressed_issues ?? [],
            $this->description,
            $this->details?->since_php_version_id,
            $this->details?->signature_type,
            $taints,
            $this->details?->value_constants ?? [],
        );
    }

    /**
     * The constant of a trait as the class using it has it: `self` in its value is that class
     *
     * @psalm-mutation-free
     */
    public function inClassUsingTrait(string $trait_name, string $class_name): self
    {
        $type = $this->type;
        $inferred_type = $this->inferred_type;
        $unresolved_node = $this->unresolved_node;

        if ($unresolved_node !== null) {
            $unresolved_node = ExpressionResolver::replaceSelf($unresolved_node, $class_name);
            $inferred_type = $inferred_type?->replaceClassLike($trait_name, $class_name);
            $type = $type?->from_docblock ? $type : $inferred_type;
        }

        return new self(
            $type,
            $inferred_type,
            $this->visibility,
            $this->location,
            $this->type_location,
            $this->stmt_location,
            $this->hasFlag(self::DEPRECATED),
            $this->hasFlag(self::FINAL),
            $unresolved_node,
            $this->details?->attributes ?? [],
            $this->details?->suppressed_issues ?? [],
            $this->description,
            $this->details?->since_php_version_id,
            $this->details?->signature_type,
            $this->details?->taint_source_types ?? 0,
            $this->details?->value_constants ?? [],
        );
    }

    /**
     * Used in the Language Server
     *
     * @psalm-mutation-free
     */
    public function getHoverMarkdown(string $const): string
    {
        $visibility_text = PropertyStorage::getVisibilityText($this->visibility);

        $value = '';
        if ($this->type) {
            $types = $this->type->getAtomicTypes();
            $type = array_values($types)[0];
            if ($type instanceof TLiteralInt || $type instanceof TLiteralFloat || $type instanceof TLiteralString) {
                $value = " = {$type->value};";
            } elseif ($type instanceof TTrue) {
                $value = ' = true;';
            } elseif ($type instanceof TFalse) {
                $value = ' = false;';
            }
        }


        return "$visibility_text const $const$value";
    }

    /**
     * @return list<AttributeStorage>
     * @psalm-mutation-free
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
}
