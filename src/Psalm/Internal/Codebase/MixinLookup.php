<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Closure;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\StarProjection;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_all;
use function array_keys;
use function array_values;
use function serialize;
use function strtolower;

/**
 * A member a class lacks is looked up in its `@mixin`s, then in those of its traits, then in those of its parent
 * class, and so on, each class's in declaration order. An interface has the mixins of the interfaces it extends after
 * its own. The mixins of a mixin are looked up right after it. The first mixin with the member wins. A `@mixin T`
 * bound to an intersection is looked up in each of its classes, and one bound to a template in the bound of that
 * template. A mixin bound to a type looked up before, or to an ancestor of a class looked up (with the same bound
 * template arguments, or bare, when generic), is skipped, and so is one bound to a class the lookup came through,
 * unless it unwraps a type argument of that class (`@mixin T` of `Wrapper<Wrapper<Reader>>`).
 *
 * @internal
 */
final class MixinLookup
{
    /**
     * @var array<string, true> parent classes and interfaces of the looked-up classes, by name and by scope key
     */
    private array $ancestors = [];

    /**
     * @var array<string, true> scope keys of the classes and traits whose mixins were looked up
     */
    private array $seen_scopes = [];

    /**
     * @var array<string, true> the ids of the types looked up
     */
    private array $looked_up = [];

    /**
     * @param Closure(ClassLikeStorage): bool $has_member
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly Codebase $codebase,
        private readonly Closure $has_member,
    ) {
    }

    /**
     * The class, the traits it uses (each followed by the traits that one uses), then the same for each of its parent
     * classes, nearest first. For an interface, each interface it extends, followed by those that one extends.
     *
     * @return list<ClassLikeStorage>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getScopes(ClassLikes $classlikes, ClassLikeStorage $storage): array
    {
        $scopes = [];

        self::addScope($classlikes, $storage, $scopes);

        foreach ($storage->parent_classes as $parent_class_lc => $_) {
            $parent_storage = $classlikes->getStorageFor($parent_class_lc);

            if ($parent_storage !== null) {
                self::addScope($classlikes, $parent_storage, $scopes);
            }
        }

        return array_values($scopes);
    }

    /**
     * @param Closure(ClassLikeStorage): bool $has_member whether a mixin class has the member
     * @param bool $self_call whether the receiver is `$this`, whose templates stay unbound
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
    ): ?array {
        return (new self($codebase, $has_member))->find($storage, $receiver, $self_call, []);
    }

    /**
     * @param array<string, ClassLikeStorage> $scopes by class name
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addScope(ClassLikes $classlikes, ClassLikeStorage $storage, array &$scopes): void
    {
        $scopes[$storage->name] = $storage;

        foreach ([...$storage->used_traits, ...$storage->direct_interface_parents] as $scope_lc => $_) {
            $scope = $classlikes->getStorageFor($scope_lc);

            if ($scope !== null && !isset($scopes[$scope->name])) {
                self::addScope($classlikes, $scope, $scopes);
            }
        }
    }

    /**
     * @param array<lowercase-string, list<Atomic>> $path the types the lookup came through, by class
     * @return array{type: TNamedObject, storage: ClassLikeStorage, declared: TNamedObject|TTemplateParam}|null
     */
    private function find(
        ClassLikeStorage $storage,
        Atomic $receiver,
        bool $self_call,
        array $path,
    ): ?array {
        $this->looked_up[$receiver->getId()] = true;
        $path[strtolower($storage->name)][] = $receiver;

        $scopes = [];
        $self_storage = $storage;

        foreach (self::getScopes($this->codebase->classlikes, $storage) as $scope) {
            $scope_key = self::scopeKey($this->codebase, $scope, $storage, $receiver, $self_call);

            // each class comes before its traits, whose `self` means that class
            if (!$scope->is_trait) {
                $self_storage = $scope;

                // the members and mixins of the parents are the receiver's already
                if ($scope !== $storage) {
                    $this->ancestors[strtolower($scope->name)] = true;
                    $this->ancestors[$scope_key] = true;
                }
            }

            $scopes[] = [$scope, $self_storage, isset($this->seen_scopes[$scope_key])];
            $this->seen_scopes[$scope_key] = true;
        }

        foreach ($scopes as [$scope, $self_storage, $seen_scope]) {
            foreach ($scope->getMixins() as $mixin) {
                // the named mixins of a class or trait shared with a class looked up before (with the same
                // template arguments, if generic) stay bound to that class, while a `@mixin T` is bound to the
                // type the receiver gives T
                if ($mixin instanceof TNamedObject && $seen_scope) {
                    continue;
                }

                // a `@mixin T` the receiver binds to what doesn't have the member (`Host<A|B>`, `Host<Tagged&Reader>`)
                // is looked up through T's bound next, at its place among the mixins, then through the bound of that
                // bound if it is a template (`T of U`), and so on
                $mixin_types = $mixin instanceof TTemplateParam ? self::getTypesToBind($mixin) : [null];

                foreach ($mixin_types as $mixin_type) {
                    $bound_mixin = $mixin instanceof TTemplateParam && $mixin_type !== null
                        ? self::bindTemplate(
                            $this->codebase,
                            $mixin,
                            $mixin_type,
                            $storage,
                            $receiver,
                            $self_call,
                        )
                        : self::bind(
                            $this->codebase,
                            $mixin,
                            $scope,
                            $self_storage,
                            $storage,
                            $receiver,
                            $self_call,
                        );
                    $found = $bound_mixin !== null ? $this->findThrough($bound_mixin, $path) : null;

                    if ($found !== null) {
                        return ['type' => $found['type'], 'storage' => $found['storage'], 'declared' => $mixin];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param array<lowercase-string, list<Atomic>> $path
     * @return array{type: TNamedObject, storage: ClassLikeStorage, ...}|null
     */
    private function findThrough(Atomic $bound_mixin, array $path): ?array
    {
        $bound_mixin_id = $bound_mixin->getId();
        $without_member = [];

        foreach (self::getClassTypes($bound_mixin) as $type) {
            $storage = $this->codebase->classlikes->getStorageFor($type->value);

            if ($storage === null
                || isset($this->looked_up[$type->getId()])
                || $this->isAncestor($type, $storage)
            ) {
                continue;
            }

            $came_through = $path[strtolower($storage->name)] ?? [];

            // a chain whose type arguments keep growing ends there
            if (!self::unwrapsAll($bound_mixin_id, $came_through)) {
                continue;
            }

            if (($this->has_member)($storage)) {
                return ['type' => $type, 'storage' => $storage];
            }

            $without_member[] = [$type, $storage];
        }

        foreach ($without_member as [$type, $storage]) {
            $found = $this->find($storage, $type, false, $path);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Whether a class looked up extends the class, with the type arguments of the type when it has some
     */
    private function isAncestor(TNamedObject $type, ClassLikeStorage $storage): bool
    {
        return isset($this->ancestors[strtolower($storage->name)])
            && (!$type instanceof TGenericObject
                || isset($this->ancestors[self::scopeKey($this->codebase, $storage, $storage, $type, false)]));
    }

    /**
     * The classes an object of the type has the members of, each with the rest of the intersection: `A&B` and `B&A`
     * for `A&B`. A template has those of its bound.
     *
     * @return list<TNamedObject>
     * @psalm-mutation-free
     */
    private static function getClassTypes(Atomic $type): array
    {
        if ($type instanceof TNamedObject && $type->extra_types === []) {
            return [$type];
        }

        $parts = self::getIntersectionParts($type);
        $class_types = [];

        foreach ($parts as $key => $part) {
            if ($part instanceof TNamedObject) {
                $other_parts = $parts;
                unset($other_parts[$key]);
                $class_types[] = $part->setIntersectionTypes($other_parts);
            }
        }

        return $class_types;
    }

    /**
     * @return array<string, TNamedObject|TIterable|TObjectWithProperties|TCallableObject>
     * @psalm-mutation-free
     */
    private static function getIntersectionParts(Atomic $type): array
    {
        if ($type instanceof TTemplateParam) {
            $parts = $type->as->isSingleAtomic() ? self::getIntersectionParts($type->as->getSingleAtomic()) : [];
        } elseif ($type instanceof TNamedObject
            || $type instanceof TIterable
            || $type instanceof TObjectWithProperties
            || $type instanceof TCallableObject
        ) {
            $part = $type->setIntersectionTypes([]);
            $parts = [$part->getKey() => $part];
        } else {
            return [];
        }

        foreach ($type->getIntersectionTypes() as $extra_type) {
            $parts += self::getIntersectionParts($extra_type);
        }

        return $parts;
    }

    /**
     * Identifies a class or trait and the type arguments and projections the receiver gives its templates
     */
    private static function scopeKey(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $receiver_storage,
        Atomic $receiver,
        bool $self_call,
    ): string {
        $class_name_lc = strtolower($class_storage->name);

        $template_types = $class_storage->template_types ?? [];

        if ($template_types === []) {
            return $class_name_lc;
        }

        $template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $class_storage,
            $receiver_storage,
            null,
            $receiver,
            $self_call,
        ) ?? [];
        $template_result = new TemplateResult([], $template_params);
        ClassTemplateParamCollector::markStarBindings(
            $template_result,
            $codebase,
            $receiver_storage,
            $receiver,
            $template_params,
        );

        $parts = [];

        foreach ($template_types as $param_name => $_) {
            $star_binding = $template_result->star_bindings[$param_name][$class_storage->name] ?? null;

            $parts[] = [
                ($template_params[$param_name][$class_storage->name] ?? null)?->getId(),
                $star_binding instanceof Union ? $star_binding->getId() : $star_binding,
                ($template_result->star_input_bounds[$param_name][$class_storage->name] ?? null)?->getId(),
            ];
        }

        return $class_name_lc . serialize($parts);
    }

    /**
     * Whether the type is a type argument of each of $receivers, or of one of their type arguments
     *
     * @param list<Atomic> $receivers
     * @psalm-pure
     */
    private static function unwrapsAll(string $id, array $receivers): bool
    {
        return array_all($receivers, static fn(Atomic $receiver): bool => self::isTypeArgumentOf($id, $receiver));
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
     * The template of a `@mixin T`, its bound, the bound of that bound when it is a template, and so on
     *
     * @return non-empty-list<Union>
     * @psalm-pure
     */
    private static function getTypesToBind(TTemplateParam $mixin): array
    {
        $types = [new Union([$mixin])];
        $template = $mixin;

        while ($template instanceof TTemplateParam) {
            $bound = $template->as;
            $extra_types = $template->extra_types;
            $template = $bound->isSingleAtomic() ? $bound->getSingleAtomic() : null;

            // the bound of `U&Tagged` with `U of Reader` is `Reader&Tagged`
            if ($extra_types !== []
                && ($template instanceof TNamedObject
                    || $template instanceof TTemplateParam
                    || $template instanceof TIterable
                    || $template instanceof TObjectWithProperties
                    || $template instanceof TCallableObject)
            ) {
                $template = $template->setIntersectionTypes([...$template->extra_types, ...$extra_types]);
                $bound = new Union([$template]);
            }

            $types[] = $bound;
        }

        return $types;
    }

    /**
     * The type the receiver gives the template of a `@mixin T`, or one of its bounds, or null when that is a union
     *
     * @param Union $type the template or the bound
     */
    private static function bindTemplate(
        Codebase $codebase,
        TTemplateParam $mixin,
        Union $type,
        ClassLikeStorage $storage,
        Atomic $receiver,
        bool $self_call,
    ): ?Atomic {
        $declaring_storage = $codebase->classlikes->getStorageFor($mixin->defining_class);

        if ($declaring_storage === null) {
            return null;
        }

        $template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $declaring_storage,
            $storage,
            null,
            $receiver,
            $self_call,
        );

        if ($template_params === null) {
            return null;
        }

        return self::expand(
            $codebase,
            TypeVariableTracker::resolveTypeVariables(
                // the bound may name other templates of the class, which the receiver binds (`Coll<V>` of a
                // `Host<int, IntColl|IntColl2>`)
                TemplateInferredTypeReplacer::replace(
                    $type,
                    new TemplateResult([], $template_params),
                    $codebase,
                ),
                $codebase,
            ),
            $declaring_storage,
            $storage,
            $receiver,
        );
    }

    /**
     * The mixin with the templates of the class declaring it replaced by their types for the receiver
     *
     * @param ClassLikeStorage $self_storage the class declaring the mixin, or using the trait declaring it
     */
    private static function bind(
        Codebase $codebase,
        TNamedObject $mixin,
        ClassLikeStorage $declaring_storage,
        ClassLikeStorage $self_storage,
        ClassLikeStorage $storage,
        Atomic $receiver,
        bool $self_call,
    ): ?TNamedObject {
        if ($declaring_storage->is_trait) {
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
        $template_result = new TemplateResult([], $template_params ?? []);
        // a receiver, not what is read: its methods take arguments, so a covariant `*` stays a `*` too
        $template_result->star_receiver = true;
        ClassTemplateParamCollector::markStarBindings(
            $template_result,
            $codebase,
            $storage,
            $receiver,
            $template_params,
        );
        $replaced_mixin = $mixin->replaceTemplateTypesWithArgTypes($template_result, $codebase);

        if ($mixin instanceof TGenericObject && $replaced_mixin instanceof TGenericObject) {
            $replaced_mixin = StarProjection::readStars($mixin, $replaced_mixin, $template_result, $codebase);
        }

        $bound_mixin = self::expand($codebase, new Union([$replaced_mixin]), $self_storage, $storage, $receiver);

        if ($template_result->star_bindings !== []
            && $mixin instanceof TGenericObject
            && $bound_mixin instanceof TGenericObject
            && $bound_mixin->hasStarProjection()
        ) {
            return self::holdReadTypes(
                $codebase,
                $mixin,
                $bound_mixin,
                $template_result,
                $self_storage,
                $storage,
                $receiver,
            );
        }

        return $bound_mixin instanceof TNamedObject ? $bound_mixin : null;
    }

    /**
     * The expanded type, or null when it is a union
     */
    private static function expand(
        Codebase $codebase,
        Union $type,
        ClassLikeStorage $self_storage,
        ClassLikeStorage $storage,
        Atomic $receiver,
    ): ?Atomic {
        $type = TypeExpander::expandUnion(
            $codebase,
            $type,
            $self_storage->name,
            $receiver instanceof TGenericObject ? $receiver : $storage->name,
            $self_storage->parent_class,
            true,
            false,
            $storage->final,
        );

        return $type->isSingleAtomic() ? $type->getSingleAtomic() : null;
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
