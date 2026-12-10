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
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_keys;
use function implode;
use function strtolower;

/**
 * A member a class lacks is looked up in its `@mixin`s, then in those of its traits, then in those of its parent
 * class, and so on, each class's in declaration order. The mixins of a mixin are looked up right after it. The first
 * mixin with the member wins, and a class reached a second time with the same template arguments (or without
 * template arguments while already on the active lookup path) is skipped.
 *
 * @internal
 */
final class MixinLookup
{
    /** Maximum distinct template instantiations of a single generic class visited in one lookup */
    private const MAX_VISITS_PER_CLASS = 16;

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
        $visited = [];
        $seen_scopes = [];
        $visit_counts = [];

        return self::find(
            $codebase,
            $storage,
            $receiver,
            $has_member,
            $self_call,
            $visited,
            $seen_scopes,
            $visit_counts,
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
            $trait_lc = strtolower($classlikes->getUnAliasedName($trait_lc));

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
     * @param array<string, true> $visited
     * @param array<string, true> $seen_scopes
     * @param array<lowercase-string, int> $visit_counts
     * @param array<lowercase-string, true> $active
     * @return array{type: TNamedObject, storage: ClassLikeStorage, declared: TNamedObject|TTemplateParam}|null
     */
    private static function find(
        Codebase $codebase,
        ClassLikeStorage $storage,
        Atomic $receiver,
        Closure $has_member,
        bool $self_call,
        array &$visited,
        array &$seen_scopes,
        array &$visit_counts,
        ?Atomic $unbound_receiver = null,
        array $active = [],
        ?string $storage_key = null,
    ): ?array {
        // the members and mixins of the class and of its parent classes are the receiver's already
        $storage_name_lc = strtolower($storage->name);
        $active[$storage_name_lc] = true;
        $storage_key ??= self::visitedKey($codebase, $storage, $storage, $receiver, $self_call);
        $visited[$storage_key] = true;

        if ($storage->template_types !== null && $storage->template_types !== []) {
            $visit_counts[$storage_name_lc] = ($visit_counts[$storage_name_lc] ?? 0) + 1;
        }

        foreach ($storage->parent_classes as $parent_class_lc => $_) {
            $active[$parent_class_lc] = true;

            try {
                $parent_storage = $codebase->classlike_storage_provider->get($parent_class_lc);
            } catch (InvalidArgumentException) {
                $visited[$parent_class_lc] = true;
                continue;
            }

            $visited[self::visitedKey($codebase, $parent_storage, $storage, $receiver, $self_call)] = true;
        }

        $scopes = [];
        $self_storage = $storage;

        foreach (self::getScopes($codebase->classlike_storage_provider, $codebase->classlikes, $storage) as $scope) {
            // each class comes before its traits, whose `self` means that class
            if (!$scope->is_trait) {
                $self_storage = $scope;
            }

            $scope_key = $scope === $storage
                ? $storage_key
                : self::visitedKey($codebase, $scope, $storage, $receiver, $self_call);
            $scopes[] = [$scope, $self_storage, isset($seen_scopes[$scope_key])];
            $seen_scopes[$scope_key] = true;
        }

        foreach ($scopes as [$scope, $self_storage, $seen_scope]) {
            foreach ($scope->getMixins() as $mixin) {
                if ($mixin instanceof TNamedObject
                    // the named mixins of a class or trait shared with a class looked up before (with the same
                    // template arguments, if generic) stay bound to that class, while a `@mixin T` is bound to the
                    // type the receiver gives T
                    && ($seen_scope
                        || isset($visited[strtolower($codebase->classlikes->getUnAliasedName($mixin->value))]))
                ) {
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

                    $mixin_name_lc = strtolower($codebase->classlikes->getUnAliasedName($bound_mixin->value));

                    // bare re-entry (e.g. a trait's `@mixin self` or a cycle back without template arguments)
                    // would drop the active class's template arguments
                    if (isset($visited[$mixin_name_lc])
                        || (!$bound_mixin instanceof TGenericObject && isset($active[$mixin_name_lc]))
                    ) {
                        continue;
                    }

                    try {
                        $mixin_storage = $codebase->classlike_storage_provider->get($mixin_name_lc);
                    } catch (InvalidArgumentException) {
                        continue;
                    }

                    $mixin_key = null;

                    if ($mixin_storage->template_types !== null && $mixin_storage->template_types !== []) {
                        $mixin_key = self::visitedKey($codebase, $mixin_storage, $mixin_storage, $bound_mixin, false);

                        if (isset($visited[$mixin_key])) {
                            continue;
                        }
                    }

                    if ($has_member($mixin_storage)) {
                        return ['type' => $bound_mixin, 'storage' => $mixin_storage, 'declared' => $mixin];
                    }

                    if ($mixin_key !== null && ($visit_counts[$mixin_name_lc] ?? 0) >= self::MAX_VISITS_PER_CLASS) {
                        continue;
                    }

                    $found = self::find(
                        $codebase,
                        $mixin_storage,
                        $bound_mixin,
                        $has_member,
                        false,
                        $visited,
                        $seen_scopes,
                        $visit_counts,
                        null,
                        $active,
                        $mixin_key,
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
     * Key identifying a class or trait for `$visited` and `$seen_scopes`. Non-generic classlikes use their lowercase
     * name; generic ones append their template arguments and star/variance projections in `<...>` so distinct
     * instantiations never collide with one another or with bare non-generic keys.
     */
    private static function visitedKey(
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
            $part = $type !== null ? $type->getId() : '';
            $star_binding = $template_result->star_bindings[$param_name][$class_storage->name] ?? null;

            if ($star_binding === true) {
                $part .= '#*';
            } elseif ($star_binding instanceof TypeArgumentProjection) {
                $part .= '#' . $star_binding->name;
            } elseif ($star_binding !== null) {
                $part .= '#' . $star_binding->getId();
            }

            $input_bound = $template_result->star_input_bounds[$param_name][$class_storage->name] ?? null;

            if ($input_bound !== null) {
                $part .= '#in:' . $input_bound->getId();
            }

            $parts[] = $part;
        }

        return $class_name_lc . '<' . implode(',', $parts) . '>';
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

            $bound_mixin = TemplateInferredTypeReplacer::replace(
                new Union([$mixin]),
                new TemplateResult([], $template_params),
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
