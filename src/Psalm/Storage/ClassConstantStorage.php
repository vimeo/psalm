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
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param ClassLikeAnalyzer::VISIBILITY_* $visibility
     * @param list<AttributeStorage> $attributes
     * @param array<int, string> $suppressed_issues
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
        public readonly bool $deprecated = false,
        public readonly bool $final = false,
        public readonly ?UnresolvedConstantComponent $unresolved_node = null,
        public readonly array $attributes = [],
        public readonly array $suppressed_issues = [],
        public readonly ?string $description = null,
        /**
         * The `analysis_php_version_id` at which this constant became available (from its own
         * `@since` tag). Null unless explicitly versioned; the owning class's
         * {@see ClassLikeStorage::$since_php_version_id} applies otherwise.
         */
        public readonly ?int $since_php_version_id = null,
        /**
         * The type the constant declares natively (PHP 8.3)
         */
        public readonly ?Union $signature_type = null,
        /**
         * The taints of its value (`@psalm-taint-source`), such as a secret key hardcoded in the class
         */
        public readonly int $taint_source_types = 0,
        /**
         * The class constants its value is made of, as classes and names
         *
         * @var list<array{string, string}>
         */
        public readonly array $value_constants = [],
        /**
         * Whether it is marked `@api`, so it is not reported as unused
         */
        public readonly bool $public_api = false,
    ) {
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
            $this->deprecated,
            $this->final,
            $this->unresolved_node,
            $this->attributes,
            $this->suppressed_issues,
            $this->description,
            $this->since_php_version_id,
            $this->signature_type,
            $taints,
            $this->value_constants,
            $this->public_api,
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
            $this->deprecated,
            $this->final,
            $unresolved_node,
            $this->attributes,
            $this->suppressed_issues,
            $this->description,
            $this->since_php_version_id,
            $this->signature_type,
            $this->taint_source_types,
            $this->value_constants,
            $this->public_api,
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
        return $this->attributes;
    }
}
