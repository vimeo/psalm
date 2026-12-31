<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function count;
use function reset;

/**
 * @internal
 */
final class ClosedInheritanceToUnion
{
    public static function map(Union $input, Codebase $codebase): Union
    {
        $new_types = [];
        $meet_inheritors = false;

        foreach ($input->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNamedObject) {
                $storage = $codebase->classlikes->getStorageFor($atomic_type->value);

                if (null === $storage || null === $storage->inheritors) {
                    $new_types[] = $atomic_type;
                    continue;
                }

                $template_result = self::getTemplateResult($atomic_type, $codebase);

                // a class that can be instantiated is one of the objects too
                if (!$storage->abstract && !$storage->is_interface) {
                    $new_types[] = $atomic_type;
                }

                foreach ($storage->inheritors->getAtomicTypes() as $inheritor) {
                    $replaced_atomic_types = TemplateInferredTypeReplacer::replace(
                        new Union([$inheritor]),
                        $template_result,
                        $codebase,
                    )->getAtomicTypes();

                    // an argument that is a template of the inherited type keeps the projection it has there
                    if ($atomic_type instanceof TGenericObject
                        && $inheritor instanceof TGenericObject
                        && count($replaced_atomic_types) === 1
                        && ($replaced_inheritor = reset($replaced_atomic_types)) instanceof TGenericObject
                    ) {
                        $replaced_atomic_types = [$replaced_inheritor->setProjections(
                            self::getProjectionsOfInheritor($inheritor, $atomic_type, $storage)
                                + $replaced_inheritor->getProjections(),
                        )];
                    }

                    foreach ($replaced_atomic_types as $replaced_atomic_type) {
                        // an inheritor listed without its type arguments has those its `@implements` passes on
                        if ($atomic_type instanceof TGenericObject
                            && $replaced_atomic_type::class === TNamedObject::class
                        ) {
                            $replaced_atomic_type = AssertionReconciler::inferTemplateParamsFromParent(
                                $codebase,
                                $replaced_atomic_type,
                                $atomic_type,
                            );
                        }

                        // an inheritor is still an object of the types the inherited one is intersected with
                        if ($atomic_type->extra_types && $replaced_atomic_type instanceof TNamedObject) {
                            $replaced_atomic_type = $replaced_atomic_type->setIntersectionTypes([
                                ...$replaced_atomic_type->extra_types,
                                ...$atomic_type->extra_types,
                            ]);
                        }

                        $new_types[] = $replaced_atomic_type;
                    }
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
     * The projections of the arguments of $object, for the arguments of $inheritor that are its templates
     *
     * @return array<int, TypeArgumentProjection>
     * @psalm-capabilities read-props
     */
    private static function getProjectionsOfInheritor(
        TGenericObject $inheritor,
        TGenericObject $object,
        ClassLikeStorage $storage,
    ): array {
        $template_offsets = [];
        $offset = 0;

        foreach ($storage->template_types ?? [] as $template_name => $templates) {
            foreach ($templates as $defining_class => $_) {
                $template_offsets[$template_name][$defining_class] = $offset++;
            }
        }

        $projections = [];

        foreach ($inheritor->type_params as $inheritor_offset => $type_param) {
            $template = $type_param->isSingleAtomic() ? $type_param->getSingleAtomic() : null;

            if ($template instanceof TTemplateParam
                && ($template_offset = $template_offsets[$template->param_name][$template->defining_class] ?? null)
                    !== null
                && ($projection = $object->getProjection($template_offset)) !== null
            ) {
                $projections[$inheritor_offset] = $projection;
            }
        }

        return $projections;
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
