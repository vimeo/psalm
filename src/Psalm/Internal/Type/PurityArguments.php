<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_slice;
use function array_values;
use function count;
use function implode;
use function reset;
use function sort;

/**
 * The purity arguments of a generic object type: the arguments of the purity templates of its
 * class, which come after its type templates. They are written in brackets before the type
 * parameters (`Traversable[pure]<int, string>`) and stored after them.
 *
 * @internal
 * @psalm-immutable
 */
final class PurityArguments
{
    /**
     * Splits type parameters into the leading type arguments and the trailing purity arguments.
     *
     * @param array<Union> $type_params
     * @return array{list<Union>, list<Union>}
     * @psalm-pure
     */
    public static function split(array $type_params): array
    {
        $type_params = array_values($type_params);
        $type_arg_count = count($type_params);

        while ($type_arg_count > 0 && Capabilities::isPurityArgument($type_params[$type_arg_count - 1])) {
            $type_arg_count--;
        }

        return [array_slice($type_params, 0, $type_arg_count), array_slice($type_params, $type_arg_count)];
    }

    /**
     * How many of the templates of a class are type templates, i.e. not purity templates.
     *
     * @psalm-mutation-free
     */
    public static function countTypeTemplates(ClassLikeStorage $storage): int
    {
        $count = 0;

        foreach ($storage->template_types ?? [] as $type_map) {
            $bound = reset($type_map);

            if (!Capabilities::isPurityType($bound)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The template each type parameter is given for, by offset: the type arguments go to the type
     * templates and the purity arguments to the purity templates, in order. Arguments past the
     * templates of their kind go to none.
     *
     * @param array<Union> $type_params
     * @return array<int, string>
     * @psalm-mutation-free
     */
    public static function getTemplateNames(array $type_params, ClassLikeStorage $storage): array
    {
        [$type_args, $purity_args] = self::split($type_params);
        $type_template_names = [];
        $purity_template_names = [];

        foreach ($storage->template_types ?? [] as $template_name => $type_map) {
            if (Capabilities::isPurityType(reset($type_map))) {
                $purity_template_names[] = $template_name;
            } else {
                $type_template_names[] = $template_name;
            }
        }

        $template_names = array_slice($type_template_names, 0, count($type_args));

        foreach (array_slice($purity_template_names, 0, count($purity_args)) as $j => $template_name) {
            $template_names[count($type_args) + $j] = $template_name;
        }

        return $template_names;
    }

    /**
     * The type parameters of a use of the class without the purity arguments it has no purity
     * templates for: what `static[P]<K, V>` becomes for a late static class that binds `P` itself
     * (`@extends Base[pure]<K, V>`) and so declares no purity template of its own.
     *
     * @param array<Union> $type_params
     * @return list<Union>
     * @psalm-mutation-free
     */
    public static function trim(array $type_params, ClassLikeStorage $storage): array
    {
        [$type_args, $purity_args] = self::split($type_params);
        $purity_template_count = count($storage->template_types ?? []) - self::countTypeTemplates($storage);

        return [...$type_args, ...array_slice($purity_args, 0, $purity_template_count)];
    }

    /**
     * The type parameters of a use of the class, with the purity arguments in the positions of the
     * purity templates: `Foo[pure]`, for a class with type templates, gives them their bounds.
     * Parameters that do not fit the templates are left alone, for the checks to report them.
     *
     * @param list<Union> $type_params
     * @return ($type_params is non-empty-list ? non-empty-list<Union> : list<Union>)
     * @psalm-mutation-free
     */
    public static function align(array $type_params, ClassLikeStorage $storage): array
    {
        [$type_args, $purity_args] = self::split($type_params);

        if ($purity_args === []) {
            return $type_params;
        }

        $type_template_count = self::countTypeTemplates($storage);

        if (count($type_args) >= $type_template_count
            || count($purity_args) > count($storage->template_types ?? []) - $type_template_count
        ) {
            return $type_params;
        }

        $i = 0;

        foreach ($storage->template_types ?? [] as $type_map) {
            if ($i++ < count($type_args)) {
                continue;
            }

            $bound = reset($type_map);

            if (Capabilities::isPurityType($bound)) {
                break;
            }

            $type_args[] = self::getOmittedArgument($bound);
        }

        return [...$type_args, ...$purity_args];
    }

    /**
     * An id of the type without the purity arguments of its objects (`Stringable` for `Stringable[_]`), whatever
     * the order of the members of its intersections
     *
     * @psalm-mutation-free
     */
    public static function getIdWithoutPurityArguments(Union $type): string
    {
        $ids = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            $members = $atomic instanceof TNamedObject
                ? [$atomic->setIntersectionTypes([]), ...array_values($atomic->extra_types)]
                : [$atomic];
            $member_ids = [];

            foreach ($members as $member) {
                $member_ids[] = $member instanceof TGenericObject && self::split($member->type_params)[0] === []
                    ? (new TNamedObject($member->value))->getId()
                    : $member->getId();
            }

            sort($member_ids);
            $ids[] = implode('&', $member_ids);
        }

        sort($ids);

        return implode('|', $ids);
    }

    /**
     * Whether the type has purity arguments
     *
     * @psalm-pure
     */
    public static function hasPurityArguments(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            $members = $atomic instanceof TNamedObject ? [$atomic, ...array_values($atomic->extra_types)] : [$atomic];

            foreach ($members as $member) {
                if ($member instanceof TGenericObject && self::split($member->type_params)[1] !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Marks as left out the purity arguments that a use without them stands for too: those equal to the bound of
     * their template, when that is its default as well. They aren't printed (`Fiber`, `Stringable`), while the bound
     * of a template defaulting to something else is (`Action[impure]` for `@psalm-purity-template P(pure)`).
     *
     * @psalm-mutation-free
     */
    public static function markOmittedPurityArguments(TGenericObject $type, ClassLikeStorage $storage): TGenericObject
    {
        $projections = $type->getProjections();
        $offset = 0;

        foreach ($storage->template_types ?? [] as $template_name => $type_map) {
            $bound = reset($type_map);
            $argument = $type->type_params[$offset] ?? null;
            $default = $storage->template_defaults[$template_name] ?? $bound;

            if ($argument !== null
                && !isset($projections[$offset])
                && Capabilities::isPurityType($bound)
                && $argument->isSingleAtomic()
                && $argument->getSingleAtomic() instanceof TCapabilities
                && Capabilities::fromType($argument) === Capabilities::fromType($bound)
                && Capabilities::fromType($default) === Capabilities::fromType($bound)
            ) {
                $projections[$offset] = TypeArgumentProjection::Omitted;
            }

            $offset++;
        }

        return $type->setProjections($projections);
    }

    /**
     * What a template argument left out of a use of the class stands for: its bound. A use of a
     * class whose templates have no bounds but purity bounds is no more specific than a use without
     * arguments, which any instance fits: those bounds stand for whatever the instance binds the
     * templates to, and are not compared invariantly. The bound of a bounded type template
     * (`@template T as object`) is still the argument, as it is without purity templates.
     *
     * @psalm-mutation-free
     */
    public static function getOmittedArgument(Union $bound): Union
    {
        return $bound->isMixed() || Capabilities::isPurityType($bound)
            ? $bound->setProperties(['had_template' => true])
            : $bound;
    }

    /**
     * Whether a template argument is one {@see self::getOmittedArgument()} gives. An argument `new`
     * inferred is marked as well, but is an omitted argument only where it says as little (`mixed`).
     *
     * @psalm-pure
     */
    public static function isOmittedArgument(Union $argument): bool
    {
        return $argument->had_template
            && ($argument->isMixed() || Capabilities::isPurityType($argument));
    }
}
