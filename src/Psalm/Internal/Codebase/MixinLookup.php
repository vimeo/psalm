<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Closure;
use InvalidArgumentException;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\StarProjection;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_keys;
use function implode;
use function strlen;
use function strtolower;

/**
 * A member a class lacks is looked up in its `@mixin`s, then in those of its traits, then in those of its parent
 * class, and so on, each class's in declaration order. The mixins of a mixin are looked up right after it. The first
 * mixin with the member wins. A mixin bound to a type looked up before, or to an ancestor of a class looked up (with
 * the same bound template arguments, or bare, when generic), is skipped, and so is one bound to a class the lookup
 * came through, unless it unwraps a type argument of that class (`@mixin T` of `Wrapper<Wrapper<Reader>>`).
 *
 * @internal
 */
final class MixinLookup
{
    /**
     * The class, the traits it uses (each followed by the traits that one uses), then the same for each of its parent
     * classes, nearest first.
     *
     * @return list<ClassLikeStorage>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getScopes(
        ClassLikeStorageProvider $classlike_storage_provider,
        ClassLikes $classlikes,
        ClassLikeStorage $storage,
    ): array {
        $scopes = [];
        $seen_traits = [];

        self::addScope($classlike_storage_provider, $classlikes, $storage, $scopes, $seen_traits);

        foreach ($storage->parent_classes as $parent_class_lc => $_) {
            try {
                $parent_storage = $classlike_storage_provider->get($parent_class_lc);
            } catch (InvalidArgumentException) {
                continue;
            }

            self::addScope($classlike_storage_provider, $classlikes, $parent_storage, $scopes, $seen_traits);
        }

        return $scopes;
    }

    /**
     * @param Closure(ClassLikeStorage): bool $has_member whether a mixin class has the member
     * @param bool $self_call whether the receiver is `$this`, whose templates stay unbound
     * @param ?Atomic $unbound_receiver the receiver without the template params a `@mixin T` is looked up through
     *     when the receiver binds `T` to what doesn't have the member, as `class-string<Host<A|B>>` does
     * @return array{type: TNamedObject, storage: ClassLikeStorage, declared: TNamedObject|TTemplateParam}|null
     *     the mixin with the member, bound for the receiver, its storage, and the mixin, as declared, of the class
     *     or of its traits or parent classes the member was reached through
     */
    public static function findMember(
        Codebase $codebase,
        ClassLikeStorage $storage,
        Atomic $receiver,
        Closure $has_member,
        bool $self_call = false,
        ?Atomic $unbound_receiver = null,
    ): ?array {
        $ancestors = [];
        $seen_scopes = [];
        $looked_up = [];

        return self::find(
            $codebase,
            $storage,
            $receiver,
            $has_member,
            $self_call,
            $ancestors,
            $seen_scopes,
            $looked_up,
            [],
            $unbound_receiver,
        );
    }

    /**
     * @param list<ClassLikeStorage> $scopes
     * @param array<lowercase-string, true> $seen_traits
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addScope(
        ClassLikeStorageProvider $classlike_storage_provider,
        ClassLikes $classlikes,
        ClassLikeStorage $storage,
        array &$scopes,
        array &$seen_traits,
    ): void {
        $scopes[] = $storage;

        foreach ($storage->used_traits as $trait_lc => $_) {
            $trait_lc = $classlikes->getUnAliasedNameLc($trait_lc);

            if (isset($seen_traits[$trait_lc])) {
                continue;
            }

            $seen_traits[$trait_lc] = true;

            try {
                $trait_storage = $classlike_storage_provider->get($trait_lc);
            } catch (InvalidArgumentException) {
                continue;
            }

            self::addScope($classlike_storage_provider, $classlikes, $trait_storage, $scopes, $seen_traits);
        }
    }

    /**
     * @param Closure(ClassLikeStorage): bool $has_member
     * @param array<string, true> $ancestors parent classes (with bound template args when generic) of looked-up classes
     * @param array<string, true> $seen_scopes
     * @param array<string, true> $looked_up the ids of the types looked up
     * @param array<lowercase-string, list<Atomic>> $path the types the lookup came through, by class
     * @return array{type: TNamedObject, storage: ClassLikeStorage, declared: TNamedObject|TTemplateParam}|null
     */
    private static function find(
        Codebase $codebase,
        ClassLikeStorage $storage,
        Atomic $receiver,
        Closure $has_member,
        bool $self_call,
        array &$ancestors,
        array &$seen_scopes,
        array &$looked_up,
        array $path,
        ?Atomic $unbound_receiver = null,
    ): ?array {
        $looked_up[$receiver->getId()] = true;
        $path[strtolower($storage->name)][] = $receiver;

        // the members and mixins of the parent classes are the receiver's already
        foreach ($storage->parent_classes as $parent_class_lc => $_) {
            $parent_class_lc = $codebase->classlikes->getUnAliasedNameLc($parent_class_lc);

            try {
                $parent_storage = $codebase->classlike_storage_provider->get($parent_class_lc);
            } catch (InvalidArgumentException) {
                $ancestors[$parent_class_lc] = true;
                continue;
            }

            $parent_name_lc = strtolower($parent_storage->name);

            if ($parent_storage->template_types !== null && $parent_storage->template_types !== []) {
                $ancestors[$parent_name_lc . '#bare'] = true;
                $ancestors[self::scopeKey($codebase, $parent_storage, $storage, $receiver, $self_call)] = true;
            } else {
                $ancestors[$parent_name_lc] = true;
            }
        }

        $scopes = [];
        $self_storage = $storage;

        foreach (self::getScopes($codebase->classlike_storage_provider, $codebase->classlikes, $storage) as $scope) {
            // each class comes before its traits, whose `self` means that class
            if (!$scope->is_trait) {
                $self_storage = $scope;
            }

            $scope_key = self::scopeKey($codebase, $scope, $storage, $receiver, $self_call);
            $scopes[] = [$scope, $self_storage, isset($seen_scopes[$scope_key])];
            $seen_scopes[$scope_key] = true;
        }

        foreach ($scopes as [$scope, $self_storage, $seen_scope]) {
            foreach ($scope->getMixins() as $mixin) {
                // the named mixins of a class or trait shared with a class looked up before (with the same
                // template arguments, if generic) stay bound to that class, while a `@mixin T` is bound to the
                // type the receiver gives T
                if ($mixin instanceof TNamedObject && $seen_scope) {
                    continue;
                }

                $mixin_receivers = $mixin instanceof TTemplateParam && $unbound_receiver !== null
                    ? [$receiver, $unbound_receiver]
                    : [$receiver];

                foreach ($mixin_receivers as $mixin_receiver) {
                    $bound_mixin = self::bind(
                        $codebase,
                        $mixin,
                        $scope,
                        $self_storage,
                        $storage,
                        $mixin_receiver,
                        $self_call,
                    );

                    if ($bound_mixin === null) {
                        continue;
                    }

                    $mixin_name_lc = $codebase->classlikes->getUnAliasedNameLc($bound_mixin->value);

                    if (isset($ancestors[$mixin_name_lc])
                        || (isset($ancestors[$mixin_name_lc . '#bare']) && !$bound_mixin instanceof TGenericObject)
                        || isset($looked_up[$bound_mixin->getId()])
                        // a chain whose type arguments keep growing ends there
                        || (isset($path[$mixin_name_lc]) && !self::unwrapsAll($bound_mixin, $path[$mixin_name_lc]))
                    ) {
                        continue;
                    }

                    try {
                        $mixin_storage = $codebase->classlike_storage_provider->get($mixin_name_lc);
                    } catch (InvalidArgumentException) {
                        continue;
                    }

                    if ($mixin_storage->template_types !== null
                        && $mixin_storage->template_types !== []
                        && isset($ancestors[self::scopeKey(
                            $codebase,
                            $mixin_storage,
                            $mixin_storage,
                            $bound_mixin,
                            false,
                        )])
                    ) {
                        continue;
                    }

                    $looked_up[$bound_mixin->getId()] = true;

                    if ($has_member($mixin_storage)) {
                        return ['type' => $bound_mixin, 'storage' => $mixin_storage, 'declared' => $mixin];
                    }

                    $found = self::find(
                        $codebase,
                        $mixin_storage,
                        $bound_mixin,
                        $has_member,
                        false,
                        $ancestors,
                        $seen_scopes,
                        $looked_up,
                        $path,
                    );

                    if ($found !== null) {
                        return ['declared' => $mixin] + $found;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Key identifying a class or trait for `$seen_scopes` and generic `$ancestors`. Non-generic classlikes use their
     * lowercase name; generic ones append their template arguments and star/variance projections in `<...>` so
     * distinct instantiations never collide with one another or with bare non-generic keys.
     */
    private static function scopeKey(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $receiver_storage,
        Atomic $receiver,
        bool $self_call,
    ): string {
        $class_name_lc = strtolower($class_storage->name);

        if ($class_storage->template_types === null || $class_storage->template_types === []) {
            return $class_name_lc;
        }

        $template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $class_storage,
            $receiver_storage,
            null,
            $receiver,
            $self_call,
        );

        if ($template_params === null) {
            return $class_name_lc . '<>';
        }

        $template_result = new TemplateResult([], $template_params);
        ClassTemplateParamCollector::markStarBindings(
            $template_result,
            $codebase,
            $receiver_storage,
            $receiver,
            $template_params,
        );

        $parts = [];

        foreach ($class_storage->template_types as $param_name => $_) {
            $type = $template_params[$param_name][$class_storage->name] ?? null;
            $type_id = $type !== null ? $type->getId() : '';
            $star_binding = $template_result->star_bindings[$param_name][$class_storage->name] ?? null;

            if ($star_binding === true) {
                $star_id = '*';
            } elseif ($star_binding instanceof TypeArgumentProjection) {
                $star_id = 'proj:' . $star_binding->name;
            } elseif ($star_binding !== null) {
                $star_id = 'type:' . $star_binding->getId();
            } else {
                $star_id = '';
            }

            $input_bound = $template_result->star_input_bounds[$param_name][$class_storage->name] ?? null;
            $input_id = $input_bound !== null ? $input_bound->getId() : '';

            $parts[] = strlen($type_id) . ':' . $type_id
                . '#' . strlen($star_id) . ':' . $star_id
                . '#' . strlen($input_id) . ':' . $input_id;
        }

        return $class_name_lc . '<' . implode(',', $parts) . '>';
    }

    /**
     * Whether $type is a type argument of each of $receivers, or of one of their type arguments
     *
     * @param list<Atomic> $receivers
     * @psalm-pure
     */
    private static function unwrapsAll(TNamedObject $type, array $receivers): bool
    {
        $id = $type->getId();

        foreach ($receivers as $receiver) {
            if (!self::isTypeArgumentOf($id, $receiver)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-pure
     */
    private static function isTypeArgumentOf(string $id, Atomic $type): bool
    {
        if (!$type instanceof TGenericObject) {
            return false;
        }

        foreach ($type->type_params as $type_param) {
            // the aliases of a recursive type are left as they are: unfolded, they hold the type again
            foreach ($type_param->getRecursiveParts() ?? $type_param->getAtomicTypes() as $atomic_type) {
                if ($atomic_type->getId() === $id || self::isTypeArgumentOf($id, $atomic_type)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The mixin with the templates of the class declaring it replaced by their types for the receiver, or null when
     * that is not a single class.
     *
     * @param ClassLikeStorage $self_storage the class declaring the mixin, or using the trait declaring it
     */
    private static function bind(
        Codebase $codebase,
        TNamedObject|TTemplateParam $mixin,
        ClassLikeStorage $declaring_storage,
        ClassLikeStorage $self_storage,
        ClassLikeStorage $storage,
        Atomic $receiver,
        bool $self_call,
    ): ?TNamedObject {
        if ($mixin instanceof TTemplateParam) {
            try {
                $declaring_storage = $codebase->classlike_storage_provider->get($mixin->defining_class);
            } catch (InvalidArgumentException) {
                return null;
            }

            $self_storage = $declaring_storage;
        } elseif ($declaring_storage->is_trait) {
            // the `self` of a trait's docblock is resolved to the trait when it is scanned
            $mixin = $mixin->replaceClassLike($declaring_storage->name, $self_storage->name);
        }

        $template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $declaring_storage,
            $storage,
            null,
            $receiver,
            $self_call,
        );

        $mixin_template_result = null;

        if ($mixin instanceof TTemplateParam) {
            if ($template_params === null) {
                return null;
            }

            $bound_mixin = TypeVariableTracker::resolveTypeVariables(
                TemplateInferredTypeReplacer::replace(
                    new Union([$mixin]),
                    new TemplateResult([], $template_params),
                    $codebase,
                ),
                $codebase,
            );
        } else {
            $mixin_template_result = new TemplateResult([], $template_params ?? []);
            // a receiver, not what is read: its methods take arguments, so a covariant `*` stays a `*` too
            $mixin_template_result->star_receiver = true;
            ClassTemplateParamCollector::markStarBindings(
                $mixin_template_result,
                $codebase,
                $storage,
                $receiver,
                $template_params,
            );
            $replaced_mixin = $mixin->replaceTemplateTypesWithArgTypes($mixin_template_result, $codebase);

            if ($mixin instanceof TGenericObject && $replaced_mixin instanceof TGenericObject) {
                $replaced_mixin = StarProjection::readStars(
                    $mixin,
                    $replaced_mixin,
                    $mixin_template_result,
                    $codebase,
                );
            }

            $bound_mixin = new Union([$replaced_mixin]);
        }

        $bound_mixin = self::expand($codebase, $bound_mixin, $self_storage, $storage, $receiver);
        $bound_mixin = $bound_mixin->isSingleAtomic() ? $bound_mixin->getSingleAtomic() : null;

        if ($mixin_template_result !== null
            && $mixin_template_result->star_bindings !== []
            && $mixin instanceof TGenericObject
            && $bound_mixin instanceof TGenericObject
            && $bound_mixin->hasStarProjection()
        ) {
            $bound_mixin = self::holdReadTypes(
                $codebase,
                $mixin,
                $bound_mixin,
                $mixin_template_result,
                $self_storage,
                $storage,
                $receiver,
            );
        }

        return $bound_mixin instanceof TNamedObject ? $bound_mixin : null;
    }

    private static function expand(
        Codebase $codebase,
        Union $type,
        ClassLikeStorage $self_storage,
        ClassLikeStorage $storage,
        Atomic $receiver,
    ): Union {
        return TypeExpander::expandUnion(
            $codebase,
            $type,
            $self_storage->name,
            $receiver instanceof TGenericObject ? $receiver : $storage->name,
            $self_storage->parent_class,
            true,
            false,
            $storage->final,
        );
    }

    /**
     * The bound mixin with each `*` holding what its slot reads from the receiver (`Box<T>` of a `Many<*>` with
     * `T of Post`: `Post`) where that is narrower than the bound of the template of the mixin. Each slot is read on
     * its own, with the star marks, so a star template inside it (`Box<Pair<T, int>>`) stays a `*` or `never`.
     * The result must not be expanded again: StarProjection::boundStars() would reset the held types to the bounds.
     */
    private static function holdReadTypes(
        Codebase $codebase,
        TGenericObject $mixin,
        TGenericObject $bound_mixin,
        TemplateResult $mixin_template_result,
        ClassLikeStorage $self_storage,
        ClassLikeStorage $storage,
        Atomic $receiver,
    ): TGenericObject {
        $read_result = clone $mixin_template_result;
        $read_result->star_receiver = false;
        $read_type_params = [];

        foreach ($mixin->type_params as $type_param) {
            $read_type_params[] = TemplateInferredTypeReplacer::replace($type_param, $read_result, $codebase);
        }

        $read_mixin = self::expand(
            $codebase,
            new Union([$mixin->setTypeParams($read_type_params)]),
            $self_storage,
            $storage,
            $receiver,
        );
        $read_mixin = $read_mixin->isSingleAtomic() ? $read_mixin->getSingleAtomic() : null;

        if (!$read_mixin instanceof TGenericObject) {
            return $bound_mixin;
        }

        $type_params = $bound_mixin->type_params;

        foreach (array_keys($bound_mixin->getProjections(), TypeArgumentProjection::Star, true) as $offset) {
            $read_type = $read_mixin->type_params[$offset] ?? null;

            if ($read_type !== null
                && UnionTypeComparator::isContainedBy($codebase, $read_type, $type_params[$offset])
            ) {
                $type_params[$offset] = $read_type;
            }
        }

        return $bound_mixin->setHeldTypes($type_params);
    }
}
