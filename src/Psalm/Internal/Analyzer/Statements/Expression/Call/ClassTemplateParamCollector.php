<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\PurityArguments;
use Psalm\Internal\Type\StarProjection;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_keys;
use function reset;
use function strtolower;

/**
 * @internal
 */
final class ClassTemplateParamCollector
{
    /**
     * The template params of a call through `__call()`, with those of the object `__call()` runs on, which type what it
     * writes to the object, next to those of the method called (a method of a mixin of the class)
     *
     * @param array<string, array<string, Union>> $class_template_params
     * @return array<string, array<string, Union>>
     */
    public static function addMagicCallParams(
        Codebase $codebase,
        array $class_template_params,
        ClassLikeStorage $class_storage,
        ?Atomic $lhs_type_part,
        bool $self_call,
    ): array {
        $magic_method_class_storage = $codebase->methods->getClassLikeStorageForMethod(
            new MethodIdentifier($class_storage->name, '__call'),
        );

        $magic_call_params = self::collect(
            $codebase,
            $magic_method_class_storage,
            $class_storage,
            '__call',
            $lhs_type_part,
            $self_call,
        ) ?? [];

        foreach ($magic_call_params as $template_name => $params_by_class) {
            $class_template_params[$template_name] = $params_by_class + ($class_template_params[$template_name] ?? []);
        }

        return $class_template_params;
    }

    /**
     * @param lowercase-string $method_name
     * @return array<string, non-empty-array<string, Union>>|null
     * @psalm-suppress MoreSpecificReturnType
     * @psalm-suppress LessSpecificReturnStatement
     */
    public static function collect(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $static_class_storage,
        ?string $method_name = null,
        ?Atomic $lhs_type_part = null,
        bool $self_call = false,
    ): ?array {
        if (($class_storage->template_types ?? []) === []
            && ($static_class_storage->template_types ?? []) === []
            && ($static_class_storage->template_extended_params ?? []) === []
        ) {
            return null;
        }

        $class_storage = self::getDocumentingClassStorage(
            $codebase,
            $class_storage,
            $static_class_storage,
            $method_name,
        );

        [$template_types, $candidate_class_storages] = self::getOverriddenTemplates(
            $codebase,
            $class_storage,
            $static_class_storage,
            $method_name,
        );

        if ($template_types === []) {
            return null;
        }

        $own_template_params = $lhs_type_part instanceof TGenericObject
            ? self::getOwnTemplateParams(
                $codebase,
                $static_class_storage,
                StarProjection::resolveReads($lhs_type_part, $codebase),
            )
            : [];
        $class_template_params = $class_storage === $static_class_storage ? $own_template_params : [];

        foreach ($template_types as $template_name => $type_map) {
            // the templates of the classes documenting the method resolve against the receiver as well
            foreach ($candidate_class_storages as $candidate_class_storage) {
                // the receiver's class has the `@method` that refines the method: its templates are its own
                if ($candidate_class_storage === $static_class_storage && $candidate_class_storage !== $class_storage) {
                    $own_type = $own_template_params[$template_name][$static_class_storage->name] ?? null;

                    if ($own_type !== null) {
                        $class_template_params[$template_name][$static_class_storage->name] = $own_type;
                    }

                    continue;
                }

                $extended_type = self::getExtendedTypeForMethod(
                    $codebase,
                    $static_class_storage,
                    $candidate_class_storage,
                    $template_name,
                    $method_name,
                );

                if ($extended_type !== null) {
                    $class_template_params[$template_name][$candidate_class_storage->name]
                        = self::resolveExtendedType(
                            $codebase,
                            $extended_type,
                            $static_class_storage,
                            $own_template_params,
                        );
                }
            }

            if ($lhs_type_part instanceof TGenericObject) {
                $class_template_params[$template_name][$class_storage->name] ??= Type::getMixed();
            } elseif (!$self_call) {
                // a receiver without type arguments is its templates' bounds, also where the templates of the
                // classes it extends are mapped already
                $class_template_params[$template_name][$class_storage->name]
                    ??= PurityArguments::getOmittedArgument(reset($type_map));
            }
        }

        return $class_template_params;
    }

    /**
     * The templates of the class of the receiver, bound to its type arguments, `mixed` for one that is missing
     *
     * @return array<string, array<string, Union>>
     * @psalm-capabilities read-props|write-this-props|write-props
     */
    private static function getOwnTemplateParams(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        TGenericObject $lhs_type_part,
    ): array {
        $lhs_type_params = TemplateDefaults::fillTypeArguments(
            TemplateStandinTypeReplacer::readGeneratorReturn($lhs_type_part->value, $lhs_type_part->type_params),
            $class_storage,
            $codebase,
            $lhs_type_part->from_docblock,
        );
        $own_template_params = [];
        $i = 0;

        foreach ($class_storage->template_types ?? [] as $type_name => $_) {
            if (isset($lhs_type_params[$i])) {
                $own_template_params[$type_name][$class_storage->name] = $lhs_type_params[$i];
            } else {
                // a purity template left out (`Box<int>`) has its default
                $own_template_params[$type_name][$class_storage->name]
                    = isset($class_storage->purity_templates[$type_name])
                        ? $class_storage->template_defaults[$type_name] ?? Type::getMixed()
                        : Type::getMixed();
            }

            $i++;
        }

        return $own_template_params;
    }

    /**
     * The templates of the class and of the classes declaring the methods it overrides, and those classes
     *
     * @return array{array<string, non-empty-array<string, Union>>, non-empty-list<ClassLikeStorage>}
     * @psalm-capabilities read-props
     */
    private static function getOverriddenTemplates(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $static_class_storage,
        ?string $method_name,
    ): array {
        $template_types = $class_storage->template_types ?? [];
        $candidate_class_storages = [$class_storage];

        if ($method_name !== null && ($static_class_storage->template_extended_params ?? []) !== []) {
            $non_trait_class_storage = $class_storage->is_trait ? $static_class_storage : $class_storage;
            $ancestor_method_ids = $non_trait_class_storage->overridden_method_ids[$method_name] ?? [];

            // a constructor overrides none: the one a class inherits is found where it is declared. A trait's method is
            // the class's own, written with the templates the class gives the trait
            $declaring_method_id = $non_trait_class_storage->declaring_method_ids[$method_name] ?? null;

            if ($declaring_method_id !== null
                && strtolower($declaring_method_id->fq_class_name) !== strtolower($non_trait_class_storage->name)
                && !$codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name)->is_trait
            ) {
                $ancestor_method_ids[] = $declaring_method_id;
            }

            // the types of a `@method` that refines the method are written with the templates of its class
            if (isset($static_class_storage->declaring_pseudo_method_ids[$method_name])) {
                $ancestor_method_ids[] = $static_class_storage->declaring_pseudo_method_ids[$method_name];
            }

            foreach ($ancestor_method_ids as $overridden_method_id) {
                $overridden_class_storage = $codebase->classlike_storage_provider->get(
                    $overridden_method_id->fq_class_name,
                );

                if ($overridden_class_storage !== $class_storage
                    && $overridden_class_storage->template_types !== null
                ) {
                    $template_types += $overridden_class_storage->template_types;
                    $candidate_class_storages[] = $overridden_class_storage;
                }
            }
        }

        return [$template_types, $candidate_class_storages];
    }

    /**
     * A trait method without a docblock takes the one of the parent method in the class using it, so its types
     * are written with the templates of that class (which the receiver may extend)
     *
     * @param lowercase-string|null $method_name
     * @psalm-capabilities read-props
     */
    private static function getDocumentingClassStorage(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $static_class_storage,
        ?string $method_name,
    ): ClassLikeStorage {
        if (!$class_storage->is_trait || $class_storage === $static_class_storage || $method_name === null) {
            return $class_storage;
        }

        $appearing_method_id = $codebase->methods->getAppearingMethodId(
            new MethodIdentifier($static_class_storage->name, $method_name),
        );

        if ($appearing_method_id === null) {
            return $class_storage;
        }

        $appearing_class_storage = $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name);

        return isset($appearing_class_storage->documenting_method_ids[$method_name])
            ? $appearing_class_storage
            : $class_storage;
    }

    /**
     * Marks the templates, by name and defining class, that the receiver binds to one of its `*`, `covariant` or
     * `contravariant` arguments: its own template of that argument, and those of the classes it extends that stand
     * for exactly that template (see TemplateResult::$star_bindings; the `X` of a `contravariant X` is what is
     * written to it).
     * A template of a class it extends that stands for a type wrapping one of them (`@implements Getter<Box<T>>`)
     * is marked with that type as it is read from the receiver (`Box<*>`), and with what it is as an input (`never`,
     * or the `X` of a `contravariant X`, in place of the template): the type that its parameters take stays the one
     * with the bound.
     *
     * @param array<string, array<string, Union>>|null $class_template_params what collect() gave
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function markStarBindings(
        TemplateResult $template_result,
        Codebase $codebase,
        ClassLikeStorage $static_class_storage,
        ?Atomic $lhs_type_part,
        ?array $class_template_params,
    ): void {
        if (!$lhs_type_part instanceof TGenericObject
            || !$lhs_type_part->hasUnknownArgument()
            || $class_template_params === null
        ) {
            return;
        }

        $own_class = $static_class_storage->name;
        $own_stars = [];
        $own_input_bounds = [];

        foreach (array_keys($static_class_storage->template_types ?? []) as $offset => $template_name) {
            $projection = self::getProjection($static_class_storage, $lhs_type_part, $offset, $template_name);

            if ($projection?->isUnknown()) {
                $own_stars[$template_name][$own_class]
                    = $projection === TypeArgumentProjection::Covariant ? $projection : true;

                $input_bound = StarProjection::getInputBound(
                    $codebase,
                    $static_class_storage,
                    $template_name,
                    $projection,
                    $lhs_type_part->type_params[$offset],
                );

                if ($input_bound !== null) {
                    $own_input_bounds[$template_name][$own_class] = $input_bound;
                }
            }
        }

        if ($own_stars === []) {
            return;
        }

        $own_params = self::getOwnTemplateParams(
            $codebase,
            $static_class_storage,
            StarProjection::resolveReads($lhs_type_part, $codebase),
        );
        $bound_result = new TemplateResult($static_class_storage->template_types ?? [], $own_params);
        $star_result = new TemplateResult($static_class_storage->template_types ?? [], $own_params);
        $star_result->markStarBindings($own_stars, $own_input_bounds);
        $input_result = $star_result->withStarPosition(true);

        $star_templates = [];
        $input_bounds = [];

        foreach ($class_template_params as $template_name => $defining_classes) {
            foreach ($defining_classes as $defining_class => $_) {
                if ($defining_class === $own_class) {
                    if (isset($own_stars[$template_name])) {
                        $star_templates[$template_name][$own_class] = $own_stars[$template_name][$own_class];
                    }

                    if (isset($own_input_bounds[$template_name])) {
                        $input_bounds[$template_name][$own_class] = $own_input_bounds[$template_name][$own_class];
                    }

                    continue;
                }

                $extended_type = self::getExtendedType($static_class_storage, $defining_class, $template_name);

                if ($extended_type === null) {
                    continue;
                }

                $input_type = TemplateInferredTypeReplacer::replace($extended_type, $input_result, $codebase);
                $extended_atomic = $extended_type->isSingleAtomic() ? $extended_type->getSingleAtomic() : null;

                if ($extended_atomic instanceof TTemplateParam
                    && isset($own_stars[$extended_atomic->param_name][$extended_atomic->defining_class])
                ) {
                    $star_templates[$template_name][$defining_class]
                        = $own_stars[$extended_atomic->param_name][$extended_atomic->defining_class];

                    if (isset($own_input_bounds[$extended_atomic->param_name])) {
                        $input_bounds[$template_name][$defining_class] = $input_type;
                    }

                    continue;
                }

                $starred_type = TemplateInferredTypeReplacer::replace($extended_type, $star_result, $codebase);
                $bound_type = TemplateInferredTypeReplacer::replace($extended_type, $bound_result, $codebase);

                if ($starred_type->getId() !== $bound_type->getId() || $input_type->getId() !== $bound_type->getId()) {
                    $star_templates[$template_name][$defining_class] = $starred_type;
                    $input_bounds[$template_name][$defining_class] = $input_type;
                }
            }
        }

        $template_result->markStarBindings($star_templates, $input_bounds);
    }

    /**
     * The projection of a type argument of the receiver: a `contravariant X` whose `X` is the bound of the template
     * is exactly `X`, as no type between them is left
     *
     * @psalm-capabilities read-props
     */
    private static function getProjection(
        ClassLikeStorage $static_class_storage,
        TGenericObject $lhs_type_part,
        int $offset,
        string $template_name,
    ): ?TypeArgumentProjection {
        $projection = $lhs_type_part->getProjection($offset);

        if ($projection !== TypeArgumentProjection::Contravariant || !isset($lhs_type_part->type_params[$offset])) {
            return $projection;
        }

        $bound = $static_class_storage->template_types[$template_name][$static_class_storage->name] ?? null;

        return $bound !== null && $bound->getId() === $lhs_type_part->type_params[$offset]->getId()
            ? null
            : $projection;
    }

    /**
     * When a trait method appears on an ancestor class (e.g. an inherited trait alias) rather than on
     * $static_class_storage itself, resolves its trait template from the appearing class's `@use` mapped through
     * $static_class_storage's inheritance of that appearing class instead of $static_class_storage's own re-import
     * of the same trait.
     *
     * @param lowercase-string|null $method_name
     */
    private static function getExtendedTypeForMethod(
        Codebase $codebase,
        ClassLikeStorage $static_class_storage,
        ClassLikeStorage $candidate_class_storage,
        string $template_name,
        ?string $method_name,
    ): ?Union {
        if ($candidate_class_storage->is_trait && $method_name !== null && !$static_class_storage->is_trait) {
            $appearing_method_id = $codebase->methods->getAppearingMethodId(
                new MethodIdentifier($static_class_storage->name, $method_name),
            );

            if ($appearing_method_id !== null
                && strtolower($appearing_method_id->fq_class_name) !== strtolower($static_class_storage->name)
                && $codebase->classlike_storage_provider->has($appearing_method_id->fq_class_name)
            ) {
                $appearing_class_storage = $codebase->classlike_storage_provider->get(
                    $appearing_method_id->fq_class_name,
                );
                $appearing_extended_type = self::getExtendedType(
                    $appearing_class_storage,
                    $candidate_class_storage->name,
                    $template_name,
                );

                if ($appearing_extended_type !== null) {
                    if ($appearing_extended_type->hasTemplate()
                        && isset($static_class_storage->template_extended_params[$appearing_class_storage->name])
                    ) {
                        $resolved_appearing_params = [];

                        foreach (array_keys(
                            $static_class_storage->template_extended_params[$appearing_class_storage->name],
                        ) as $param_name) {
                            $resolved_param = self::getExtendedType(
                                $static_class_storage,
                                $appearing_class_storage->name,
                                $param_name,
                            );

                            if ($resolved_param !== null) {
                                $resolved_appearing_params[$param_name] = $resolved_param;
                            }
                        }

                        if ($resolved_appearing_params !== []) {
                            return TemplateInferredTypeReplacer::replace(
                                $appearing_extended_type,
                                TemplateResult::fromExtendedParams([
                                    $appearing_class_storage->name => $resolved_appearing_params,
                                ]),
                                $codebase,
                            );
                        }
                    }

                    return $appearing_extended_type;
                }
            }
        }

        return self::getExtendedType(
            $static_class_storage,
            $candidate_class_storage->name,
            $template_name,
        );
    }

    /**
     * What the class extends a template of one of its ancestors with, through the classes in between (`ParentBox::T`
     * is `Middle::U`, which is `Child::V`), or null for any other template
     *
     * @psalm-external-mutation-free
     */
    public static function getExtendedType(
        ClassLikeStorage $static_class_storage,
        string $defining_class,
        string $template_name,
    ): ?Union {
        $extended_params = $static_class_storage->template_extended_params ?? [];
        $extended_type = $extended_params[$defining_class][$template_name] ?? null;

        return $extended_type?->hasTemplate()
            ? TypeCombiner::combine(Methods::getExtendedTemplatedTypes(
                new TTemplateParam($template_name, Type::getMixed(), $defining_class),
                $extended_params,
            ))
            : $extended_type;
    }

    /**
     * The type a class extends a template with, with its constants expanded and its templates replaced by the type
     * arguments of the receiver
     *
     * @param array<string, array<string, Union>> $own_template_params
     */
    private static function resolveExtendedType(
        Codebase $codebase,
        Union $extended_type,
        ClassLikeStorage $static_class_storage,
        array $own_template_params,
    ): Union {
        $extended_atomic = $extended_type->isSingleAtomic() ? $extended_type->getSingleAtomic() : null;

        if ($extended_atomic instanceof TTemplateParam
            && $extended_atomic->extra_types === []
            && isset($own_template_params[$extended_atomic->param_name][$extended_atomic->defining_class])
        ) {
            return $own_template_params[$extended_atomic->param_name][$extended_atomic->defining_class];
        }

        $types = [];

        foreach ($extended_type->getAtomicTypes() as $atomic_type) {
            if (!ConstFetchAnalyzer::isConstantType($codebase, $atomic_type)) {
                $types[] = $atomic_type;
                continue;
            }

            $fq_classlike_name = $atomic_type instanceof TClassConstant ? $atomic_type->fq_classlike_name : null;

            $types = [...$types, ...TypeExpander::expandAtomic(
                $codebase,
                $atomic_type,
                $fq_classlike_name,
                $fq_classlike_name,
                null,
                true,
                true,
            )];
        }

        $expanded_type = TypeCombiner::combine($types, $codebase);

        return $own_template_params === []
            ? $expanded_type
            : TemplateInferredTypeReplacer::replace(
                $expanded_type,
                new TemplateResult($static_class_storage->template_types ?? [], $own_template_params),
                $codebase,
            );
    }
}
