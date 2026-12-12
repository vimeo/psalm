<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Codebase\Methods;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\MutableUnion;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_merge;
use function array_shift;
use function array_values;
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
            }

            if ($types_to_add) {
                $union->removeType($key);

                foreach ($types_to_add as $extra_added_type) {
                    $union->addType(
                        $atomic_type instanceof TTemplateParam && $extra_added_type !== $atomic_type
                            ? self::withIntersectionTypes($extra_added_type, $atomic_type->extra_types)
                            : $extra_added_type,
                    );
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
     * Re-applies the intersection constraints of a replaced template param (`T&Countable`) to its replacement.
     *
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $extra_types
     * @psalm-pure
     */
    private static function withIntersectionTypes(Atomic $replacement, array $extra_types): Atomic
    {
        if (!$extra_types) {
            return $replacement;
        }

        if ($replacement instanceof TNamedObject
            || $replacement instanceof TTemplateParam
            || $replacement instanceof TIterable
            || $replacement instanceof TObjectWithProperties
        ) {
            return $replacement->setIntersectionTypes(array_merge($extra_types, $replacement->extra_types));
        }

        if ($replacement instanceof TObject) {
            $first_extra_type = array_shift($extra_types);

            if ($replacement instanceof TCallableObject) {
                // the comparators only honour a `callable-object` that is a member of another type's intersection
                $extra_types = array_merge(
                    $extra_types,
                    $replacement->extra_types,
                    [$replacement->getKey() => $replacement],
                );
            }

            return $extra_types
                ? $first_extra_type->setIntersectionTypes(array_merge($first_extra_type->extra_types, $extra_types))
                : $first_extra_type;
        }

        return $replacement;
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
