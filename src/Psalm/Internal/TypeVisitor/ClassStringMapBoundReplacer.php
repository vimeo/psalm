<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_any;
use function array_shift;
use function array_values;
use function assert;

/**
 * Replaces the template of a class-string-map by its bound, leaving every other template as it is
 *
 * @internal
 */
final class ClassStringMapBoundReplacer extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly TClassStringMap $map,
    ) {
    }

    /**
     * @psalm-pure
     */
    public static function getKeyType(TClassStringMap $map): Union
    {
        return new Union([self::getBoundClassString($map)]);
    }

    public static function getValueType(TClassStringMap $map): Union
    {
        $value_type = $map->value_param;

        (new self($map))->traverse($value_type);

        return $value_type;
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TClassStringMap && $type->param_name === $this->map->param_name) {
            // an inner map declaring the same template name shadows it
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if (($type instanceof TNamedObject
                || $type instanceof TTemplateParam
                || $type instanceof TIterable
                || $type instanceof TObjectWithProperties
                || $type instanceof TCallableObject)
            && $type->extra_types
        ) {
            $type = $this->replaceInIntersection($type);

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($type instanceof TTemplateParam && $this->isTemplateOfMap($type)) {
            $type = $this->map->as_type ?? new TObject();

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($type instanceof TTemplateParamClass
            && $type->param_name === $this->map->param_name
            && $type->defining_class === 'class-string-map'
        ) {
            $type = self::getBoundClassString($this->map);

            return self::DONT_TRAVERSE_CHILDREN;
        }

        return null;
    }

    private function replaceInIntersection(
        TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject $intersection,
    ): TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject {
        $parts = [];
        $is_object = false;

        foreach ([$intersection->setIntersectionTypes([]), ...array_values($intersection->extra_types)] as $part) {
            if (!$part instanceof TTemplateParam || $part->extra_types || !$this->isTemplateOfMap($part)) {
                $this->traverse($part);
                $parts[] = $part;
            } elseif ($this->map->as_type) {
                $parts[] = $this->map->as_type->setIntersectionTypes([]);
                $parts = [...$parts, ...array_values($this->map->as_type->extra_types)];
            } else {
                $is_object = true;
            }
        }

        // object&Bar is Bar, but object&iterable is no array
        if ($is_object && !array_any($parts, self::isObject(...))) {
            $parts[] = new TObjectWithProperties([]);
        }

        $type = array_shift($parts);
        assert($type !== null);
        $extra_types = [];

        foreach ($parts as $part) {
            $extra_types[$part->getKey()] = $part;
        }

        return $type->setIntersectionTypes($extra_types);
    }

    /**
     * @psalm-pure
     */
    private static function isObject(Atomic $type): bool
    {
        return $type instanceof TTemplateParam ? $type->as->isObjectType() : $type->isObjectType();
    }

    /**
     * @psalm-mutation-free
     */
    private function isTemplateOfMap(TTemplateParam $template): bool
    {
        return $template->param_name === $this->map->param_name
            && $template->defining_class === 'class-string-map';
    }

    /**
     * @psalm-pure
     */
    private static function getBoundClassString(TClassStringMap $map): TClassString
    {
        return new TClassString($map->as_type->value ?? 'object', $map->as_type);
    }
}
