<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_keys;
use function array_search;
use function array_values;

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

                $replaced_inheritors = TemplateInferredTypeReplacer::replace(
                    $atomic_type instanceof TGenericObject
                        ? self::setProjectionsOfObject($storage->inheritors, $atomic_type, $storage)
                        : $storage->inheritors,
                    $template_result,
                    $codebase,
                );

                // a class that can be instantiated is one of the objects too
                if (!$storage->abstract && !$storage->is_interface) {
                    $new_types[] = $atomic_type;
                }

                foreach ($replaced_inheritors->getAtomicTypes() as $replaced_atomic_type) {
                    // an inheritor listed without its type arguments has those its `@implements` passes on
                    if ($atomic_type instanceof TGenericObject
                        && $replaced_atomic_type::class === TNamedObject::class
                    ) {
                        $replaced_atomic_type = AssertionReconciler::inferTemplateParamsFromParent(
                            $codebase,
                            $replaced_atomic_type,
                            $atomic_type,
                        );
                    } elseif ($replaced_atomic_type instanceof TGenericObject) {
                        // a `*` holds the bound of the template of the inheritor
                        $replaced_atomic_type = StarProjection::resolve($replaced_atomic_type, $codebase);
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
     * The inheritors with each argument that is a template of the inherited type taking the projection of the argument
     * of $object, or a `*` when that is another one than the projection the list writes
     *
     * @psalm-capabilities read-props
     */
    private static function setProjectionsOfObject(
        Union $inheritors,
        TGenericObject $object,
        ClassLikeStorage $storage,
    ): Union {
        $template_names = array_keys($storage->template_types ?? []);
        $new_types = [];

        foreach ($inheritors->getAtomicTypes() as $inheritor) {
            if ($inheritor instanceof TGenericObject) {
                $type_params = $inheritor->type_params;
                $projections = $inheritor->getProjections();

                foreach ($inheritor->type_params as $offset => $type_param) {
                    $template = $type_param->isSingleAtomic() ? $type_param->getSingleAtomic() : null;

                    if (!$template instanceof TTemplateParam || $template->defining_class !== $storage->name) {
                        continue;
                    }

                    $template_offset = array_search($template->param_name, $template_names, true);
                    $projection = $template_offset === false ? null : $object->getProjection($template_offset);

                    if ($projection === null) {
                        continue;
                    }

                    $written = $projections[$offset] ?? null;

                    if ($written === null) {
                        $projections[$offset] = $projection;
                    } elseif ($written !== $projection && $projection->isUnknown()) {
                        $projections[$offset] = TypeArgumentProjection::Star;
                    }

                    // resolved to the bound of the template of the inheritor once replaced
                    if ($projections[$offset] === TypeArgumentProjection::Star) {
                        $type_params[$offset] = Type::getMixed();
                    }
                }

                $inheritor = $inheritor->setHeldTypes(array_values($type_params))->setProjections($projections);
            }

            $new_types[] = $inheritor;
        }

        return $inheritors->setTypes($new_types);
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
