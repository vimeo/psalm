<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TShapeWithConstantKeys;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_diff_key;
use function array_filter;
use function assert;
use function strtolower;

use const ARRAY_FILTER_USE_KEY;

/**
 * @internal
 */
final class ClasslikeReplacer extends MutableTypeVisitor
{
    private readonly string $old;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        string $old,
        private readonly string $new,
    ) {
        $this->old = strtolower($old);
    }

    #[Override]
    public function traverse(TypeNode &$node): bool
    {
        if (!$node instanceof TKeyedArray || !$node->hasDisjointMembers()) {
            return parent::traverse($node);
        }

        $members = $node->getDisjointMembers();
        $shapes = $members;
        $this->traverseArray($shapes);

        if ($shapes !== $members) {
            // keys of different shapes may now be the same one
            $shape = TypeCombiner::combine($shapes)->getAtomicTypes()['array'] ?? $node;
            /** @var T $node */
            $node = $shape instanceof TKeyedArray
                ? $shape->setRefinesNativeArray($node->refines_native_array)->setFromDocblock($node->from_docblock)
                : $shape;
        }

        return true;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TClassConstant) {
            if (strtolower($type->fq_classlike_name) === $this->old) {
                $type = new TClassConstant(
                    $this->new,
                    $type->const_name,
                    $type->from_docblock,
                    $type->from_static || $this->old === 'static',
                );
            }
        } elseif ($type instanceof TClassString) {
            if ($type->as !== 'object' && strtolower($type->as) === $this->old) {
                $type = $type->setAs($this->new, $type->as_type);
            }
        } elseif ($type instanceof TNamedObject || $type instanceof TLiteralClassString) {
            if (strtolower($type->value) === $this->old) {
                $type = $type->setValue($this->new);
            }
        } elseif ($type instanceof TKeyedArray || $type instanceof TShapeWithConstantKeys) {
            $type = $this->replaceClassKey($type);
        }
        return null;
    }

    /**
     * Renames the key `Old::class` of a shape to `New::class`. If the shape has both, the value is one of either.
     *
     * @psalm-external-mutation-free
     */
    private function replaceClassKey(TKeyedArray|TShapeWithConstantKeys $shape): TKeyedArray|TShapeWithConstantKeys
    {
        $old_keys = array_filter(
            $shape->class_strings ?? [],
            fn(string $key): bool => strtolower($key) === $this->old,
            ARRAY_FILTER_USE_KEY,
        );

        if ($old_keys === []) {
            return $shape;
        }

        $class_strings = array_diff_key($shape->class_strings ?? [], $old_keys) + [$this->new => true];
        $properties = [];

        foreach ($shape->properties as $key => $type) {
            $key = isset($old_keys[$key]) ? $this->new : $key;
            $properties[$key] = isset($properties[$key])
                ? Type::combineUnionTypes(
                    $properties[$key],
                    $type,
                    possibly_undefined: ($properties[$key]->flags & Union::POSSIBLY_UNDEFINED) !== 0 && ($type->flags & Union::POSSIBLY_UNDEFINED) !== 0,
                )
                : $type;
        }

        assert($properties !== []);

        if ($shape instanceof TShapeWithConstantKeys) {
            return new TShapeWithConstantKeys(
                $properties,
                $shape->constant_keys,
                $class_strings,
                $shape->type,
                $shape->non_empty,
                $shape->fallback_params,
                $shape->from_docblock,
            );
        }

        $replaced = $shape->withItems($properties, $shape->fallback_params, $class_strings);

        // withItems() gives a TArray for a lone `never`
        return $replaced instanceof TKeyedArray ? $replaced : $shape;
    }
}
