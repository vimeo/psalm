<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Gives the template of a class-string-map another name, leaving every other template as it is
 *
 * @internal
 */
final class ClassStringMapTemplateRenamer extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly string $old_name,
        private readonly string $new_name,
    ) {
    }

    public static function rename(TClassStringMap $map, string $new_name): TClassStringMap
    {
        return new TClassStringMap(
            $new_name,
            $map->as_type,
            self::renameIn($map->value_param, $map->param_name, $new_name),
            $map->from_docblock,
        );
    }

    public static function renameIn(Union $type, string $old_name, string $new_name): Union
    {
        (new self($old_name, $new_name))->traverse($type);

        return $type;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TClassStringMap && $type->param_name === $this->old_name) {
            // an inner map declaring the same template name shadows it
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ((!$type instanceof TTemplateParam
                && !$type instanceof TTemplateParamClass
                && !$type instanceof TTemplatePropertiesOf)
            || $type->param_name !== $this->old_name
            || $type->defining_class !== 'class-string-map'
        ) {
            return null;
        }

        $type = match (true) {
            $type instanceof TTemplateParam => $this->renameParam($type),
            $type instanceof TTemplateParamClass => new TTemplateParamClass(
                $this->new_name,
                $type->as,
                $type->as_type,
                $type->defining_class,
                $type->from_docblock,
                $type->is_interface,
                $type->is_enum,
                $type->template_bound,
                $type->narrowed_bounds,
                $type->union_bound,
            ),
            $type instanceof TTemplatePropertiesOf => new TTemplatePropertiesOf(
                $this->new_name,
                $type->defining_class,
                $this->renameParam($type->as),
                $type->visibility_filter,
                $type->from_docblock,
            ),
        };

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    private function renameParam(TTemplateParam $param): TTemplateParam
    {
        return (new TTemplateParam(
            $this->new_name,
            $param->as,
            $param->defining_class,
            [],
            $param->from_docblock,
        ))->setIntersectionTypes($param->extra_types);
    }
}
