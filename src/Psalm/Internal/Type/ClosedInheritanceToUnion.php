<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

/**
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-props|write-refs
 */
final class ClosedInheritanceToUnion
{
    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function map(Union $input, Codebase $codebase): Union
    {
        $new_types = [];
        $meet_inheritors = false;

        foreach ($input->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNamedObject) {
                $storage = $codebase->classlikes->getStorageFor($atomic_type->value);
                $inheritors = $storage === null ? null : self::getInheritors($codebase, $storage);

                if (null === $storage || null === $inheritors) {
                    $new_types[] = $atomic_type;
                    continue;
                }

                $template_result = self::getTemplateResult($atomic_type, $codebase);

                $replaced_inheritors = TemplateInferredTypeReplacer::replace(
                    $inheritors,
                    $template_result,
                    $codebase,
                );

                // a class that can be instantiated is one of the objects too
                if (!$storage->abstract && !$storage->is_interface) {
                    $new_types[] = $atomic_type;
                }

                foreach ($replaced_inheritors->getAtomicTypes() as $replaced_atomic_type) {
                    // an inheritor is still an object of the types the inherited one is intersected with
                    if ($atomic_type->extra_types && $replaced_atomic_type instanceof TNamedObject) {
                        $replaced_atomic_type = $replaced_atomic_type->setIntersectionTypes([
                            ...$replaced_atomic_type->extra_types,
                            ...$atomic_type->extra_types,
                        ]);
                    }

                    $new_types[] = $replaced_atomic_type;
                }

                $meet_inheritors = true;
            } else {
                $new_types[] = $atomic_type;
            }
        }

        if (!$meet_inheritors) {
            return $input;
        }

        return $input->setTypes($new_types);
    }

    /**
     * The types `@psalm-inheritors` allows, the type aliases it names being replaced: one imported from another class
     * is only known once every class is scanned
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function getInheritors(Codebase $codebase, ClassLikeStorage $storage): ?Union
    {
        return $storage->inheritors === null
            ? null
            : TypeExpander::expandUnion($codebase, $storage->inheritors, $storage->name, $storage->name, null);
    }

    /**
     * @psalm-mutation-free
     */
    private static function getTemplateResult(TNamedObject $object, Codebase $codebase): TemplateResult
    {
        if (!$object instanceof TGenericObject) {
            return new TemplateResult([], []);
        }

        $storage = $codebase->classlikes->getStorageFor($object->value);

        if (null === $storage || null === $storage->template_types) {
            return new TemplateResult([], []);
        }

        $lower_bounds = [];
        $offset = 0;

        foreach ($storage->template_types as $template_name => $templates) {
            foreach ($templates as $defining_class => $as_type) {
                $lower_bounds[$template_name][$defining_class] = $object->type_params[$offset++] ?? $as_type;
            }
        }

        return new TemplateResult($storage->template_types, $lower_bounds);
    }
}
