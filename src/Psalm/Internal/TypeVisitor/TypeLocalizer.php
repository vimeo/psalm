<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateShapeKeys;
use Psalm\Type;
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

use function array_values;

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
                $types_to_add = $atomic_type->extra_types
                    ? array_values(TemplateInferredTypeReplacer::replaceIntersectedTemplate(
                        $atomic_type,
                        fn(TTemplateParam $template): ?Union
                            => ($types = Methods::getExtendedTemplatedTypes($template, $this->extends))
                                ? new Union($types)
                                : null,
                        null,
                        true,
                    )?->getAtomicTypes() ?? [])
                    : Methods::getExtendedTemplatedTypes(
                        $atomic_type,
                        $this->extends,
                    );
            } elseif ($atomic_type instanceof TTemplateParamClass
                && isset($this->extends[$atomic_type->defining_class][$atomic_type->param_name])
            ) {
                $types_to_add = self::getExtendedClassStrings($atomic_type, $this->extends);
            }

            if ($types_to_add) {
                $union->removeType($key);

                foreach ($types_to_add as $extra_added_type) {
                    $union->addType($extra_added_type);
                }
            } elseif ($template_keys = TemplateShapeKeys::getTemplateKeys($atomic_type)) {
                $names = [];

                foreach ($template_keys as $template_key => $template) {
                    $types = Methods::getExtendedTemplatedTypes($template, $this->extends);
                    $names[$template_key] = new Union($types ?: [$template]);
                }

                $localized_type = TemplateShapeKeys::rename($atomic_type, $names, null, true);

                if ($localized_type !== $atomic_type) {
                    $union->removeType($key);
                    $union->addType($localized_type);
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
        $extended_types = Methods::getExtendedTemplatedTypes(
            new TTemplateParam($class_string->param_name, Type::getMixed(), $class_string->defining_class),
            $extends,
        );

        $class_strings = [];

        foreach ($extended_types as $type) {
            if ($type instanceof TNamedObject) {
                $class_strings[] = new TClassString($type->value, $type, from_docblock: $class_string->from_docblock);
            } elseif ($type instanceof TTemplateParam) {
                $bound = $type->as->getSingleAtomic();

                $class_strings[] = new TTemplateParamClass(
                    $type->param_name,
                    $type->as->hasMixed() ? 'object' : $type->as->getId(),
                    $bound instanceof TNamedObject ? $bound : null,
                    $type->defining_class,
                    $class_string->from_docblock,
                );
            } elseif ($type instanceof TObject || $type instanceof TMixed) {
                $class_strings[] = new TClassString(from_docblock: $class_string->from_docblock);
            }
        }

        return $class_strings;
    }
}
