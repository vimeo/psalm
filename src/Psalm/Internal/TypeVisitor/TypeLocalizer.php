<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Codebase\Methods;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\MutableUnion;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function count;

/**
 * @internal
 */
final class TypeLocalizer extends MutableTypeVisitor
{
    /**
     * @param array<string, array<string, Union>> $extends
     * @psalm-mutation-free
     */
    public function __construct(
        private array $extends,
        private readonly string $base_fq_class_name,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof Union) {
            $union = $type->getBuilder();
        } elseif ($type instanceof MutableUnion) {
            $union = $type;
        } else {
            return null;
        }

        foreach ($union->getAtomicTypes() as $key => $atomic_type) {
            $types_to_add = [];

            if ($atomic_type instanceof TTemplateParam
                && ($atomic_type->defining_class === $this->base_fq_class_name
                    || isset($this->extends[$atomic_type->defining_class]))
            ) {
                $types_to_add = Methods::getExtendedTemplatedTypes(
                    $atomic_type,
                    $this->extends,
                );
            } elseif ($atomic_type instanceof TTemplateParamClass
                && isset($this->extends[$atomic_type->defining_class][$atomic_type->param_name])
            ) {
                $types_to_add = self::getExtendedClassStrings($atomic_type, $this->extends);
            } elseif ($atomic_type instanceof TTemplateParamClass
                && ($template_bound = $atomic_type->template_bound)
                && ($template_bound->defining_class === $this->base_fq_class_name
                    || isset($this->extends[$template_bound->defining_class]))
                && ($extended_bound = Methods::getExtendedTemplatedTypes($template_bound, $this->extends)) !== []
            ) {
                // `@template C of U`, with U of the class: a template can't be bounded by several classes, so the
                // class-string is then one of those of U
                $types_to_add = count($extended_bound) === 1
                    ? [$atomic_type->replaceTemplateBound(new Union($extended_bound))]
                    : self::getClassStringsOf($extended_bound, $atomic_type);
            }

            if ($types_to_add) {
                $union->removeType($key);

                foreach ($types_to_add as $extra_added_type) {
                    $union->addType($extra_added_type);
                }
            }
        }

        if ($type instanceof Union) {
            $type = $union->freeze();
        } else {
            $type = $union;
        }

        return null;
    }

    /**
     * The class-strings of what a descendant passes for the `T` of a `class-string<T>`
     *
     * @param array<string, array<string, Union>> $extends
     * @return list<TClassString>
     * @psalm-pure
     */
    private static function getExtendedClassStrings(TTemplateParamClass $class_string, array $extends): array
    {
        return self::getClassStringsOf(
            Methods::getExtendedTemplatedTypes(
                new TTemplateParam($class_string->param_name, Type::getMixed(), $class_string->defining_class),
                $extends,
            ),
            $class_string,
        );
    }

    /**
     * The class-strings of the objects of $types, as $class_string: those of a template bounded by several classes, of
     * which a class-string can only have one
     *
     * @param array<Atomic> $types
     * @return list<TClassString>
     * @psalm-pure
     */
    public static function getClassStringsOf(array $types, TClassString $class_string): array
    {
        $class_strings = [];

        foreach ($types as $type) {
            if ($type instanceof TNamedObject) {
                $class_strings[] = new TClassString(
                    $type->value,
                    $type,
                    is_interface: $class_string->is_interface,
                    is_enum: $class_string->is_enum,
                    from_docblock: $class_string->from_docblock,
                );
            } elseif ($type instanceof TTemplateParam) {
                $bound = $type->as->getSingleAtomic();

                $class_strings[] = TTemplateParamClass::ofTemplateBoundedByTemplate(
                    $type,
                    $class_string->from_docblock,
                    $class_string->is_interface,
                    $class_string->is_enum,
                )
                    ?? new TTemplateParamClass(
                        $type->param_name,
                        $type->as->hasMixed() ? 'object' : $type->as->getId(),
                        $bound instanceof TNamedObject ? $bound : null,
                        $type->defining_class,
                        $class_string->from_docblock,
                        $class_string->is_interface,
                        $class_string->is_enum,
                    );
            } elseif ($type instanceof TObject || $type instanceof TMixed) {
                $class_strings[] = new TClassString(
                    is_interface: $class_string->is_interface,
                    is_enum: $class_string->is_enum,
                    from_docblock: $class_string->from_docblock,
                );
            }
        }

        return $class_strings;
    }
}
