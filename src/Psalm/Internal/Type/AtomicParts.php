<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TEmptyNumeric;
use Psalm\Type\Atomic\TEmptyScalar;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyScalar;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;

use function array_any;
use function array_push;
use function array_slice;
use function array_values;

/**
 * The disjoint types that a type standing for values of several kinds is made of, so that it can be intersected with
 * a type overlapping only one of them: `callable` and `string` share the `callable-string`, `iterable` and `object`
 * the `Traversable`, `numeric` and `string` the `numeric-string`.
 *
 * @internal
 */
final class AtomicParts
{
    /**
     * The parts of a type to intersect with another type
     *
     * @return non-empty-list<Atomic>|null null for a type that is not made of several kinds, or where the comparators
     *     already find the overlap: the Traversable half of an iterable compared with a class, the classes and the
     *     function names a callable may be
     */
    public static function split(Atomic $type, Atomic $other, Codebase $codebase): ?array
    {
        $from_docblock = $type->from_docblock;

        if ($type instanceof TIterable) {
            return $other instanceof TNamedObject ? null : self::splitIterable($type, $codebase);
        }

        if ($type::class === TCallable::class) {
            if ($other instanceof TLiteralString) {
                return null;
            }

            if ($other instanceof TNamedObject) {
                // a Closure of the signature of the callable
                return $other->value === 'Closure'
                    ? [new TClosure(
                        $type->params,
                        $type->return_type,
                        $type->purity,
                        [],
                        [],
                        $from_docblock,
                        templates: $type->templates,
                    )]
                    : null;
            }

            $parts = self::splitCallable($type);

            // as with a class, whether a Traversable may be invokable is up to the comparators
            return $other instanceof TIterable ? [$parts[0], $parts[1]] : $parts;
        }

        return self::getKindParts($type);
    }

    /**
     * The parts of a type that stands for several kinds: numeric, array-key and the scalars
     *
     * @return non-empty-list<Atomic>|null
     * @psalm-pure
     */
    public static function getKindParts(Atomic $type): ?array
    {
        $from_docblock = $type->from_docblock;

        return match ($type::class) {
            TNumeric::class => [
                new TInt($from_docblock),
                new TFloat($from_docblock),
                new TNumericString($from_docblock),
            ],
            TArrayKey::class => [new TInt($from_docblock), new TString($from_docblock)],
            TEmptyNumeric::class => [
                new TLiteralInt(0, $from_docblock),
                new TLiteralFloat(0.0, $from_docblock),
                TLiteralString::make('0', $from_docblock),
            ],
            default => self::getScalarParts($type),
        };
    }

    /**
     * The parts of a scalar, of a non-empty-scalar (what is not falsy) and of an empty-scalar (what is falsy, or the
     * string '0')
     *
     * @return non-empty-list<Atomic>|null
     * @psalm-pure
     */
    public static function getScalarParts(Atomic $type): ?array
    {
        $from_docblock = $type->from_docblock;

        return match ($type::class) {
            TScalar::class => [
                new TInt($from_docblock),
                new TFloat($from_docblock),
                new TString($from_docblock),
                new TBool($from_docblock),
            ],
            TNonEmptyScalar::class => [
                new TIntRange(null, -1, $from_docblock),
                new TIntRange(1, null, $from_docblock),
                new TFloat($from_docblock),
                new TNonFalsyString($from_docblock),
                new TTrue($from_docblock),
            ],
            TEmptyScalar::class => [
                new TLiteralInt(0, $from_docblock),
                new TLiteralFloat(0.0, $from_docblock),
                TLiteralString::make('', $from_docblock),
                TLiteralString::make('0', $from_docblock),
                new TFalse($from_docblock),
            ],
            default => null,
        };
    }

    /**
     * The parts of a scalar that are of one kind, as a runtime check proves them (not docblock-only)
     *
     * @param class-string<TInt>|class-string<TFloat>|class-string<TString>|class-string<TBool> $kind
     * @return list<Atomic>
     * @psalm-pure
     */
    public static function getScalarPartsOfKind(TScalar $type, string $kind): array
    {
        $parts = [];

        foreach (self::getScalarParts($type) ?? [] as $part) {
            if ($part instanceof $kind) {
                $parts[] = $part->setFromDocblock(false);
            }
        }

        return $parts;
    }

    /**
     * The object half of an iterable, of its key and value types (or the given ones) and its purity
     *
     * @param array{Union, Union}|null $type_params
     * @psalm-pure
     */
    public static function getTraversable(TIterable $type, ?array $type_params = null): TNamedObject
    {
        $from_docblock = $type->from_docblock;
        $is_impure = $type->purity->getId() === Type::getImpure()->getId();

        if (!$type->has_docblock_params && $type_params === null && $is_impure) {
            return new TNamedObject('Traversable', false, false, $type->extra_types, $from_docblock);
        }

        $type_params ??= $type->type_params;

        // the purity of the iterable is the last template of Traversable
        return new TGenericObject(
            'Traversable',
            $is_impure ? $type_params : [...$type_params, $type->purity],
            false,
            false,
            $type->extra_types,
            $from_docblock,
        );
    }

    /**
     * The types of a union, with each iterable replaced by the array and the Traversable it may be
     *
     * @param non-empty-array<string, Atomic> $types
     * @return non-empty-array<string, Atomic>
     */
    public static function splitIterables(array $types, Codebase $codebase): array
    {
        $split_types = [];

        foreach ($types as $key => $type) {
            if (!$type instanceof TIterable) {
                $split_types[$key] = $type;

                continue;
            }

            foreach (self::splitIterable($type, $codebase) as $part) {
                $split_types[$part->getKey()] = $part;
            }
        }

        return $split_types;
    }

    /**
     * The types of a union, with each type that stands for several kinds replaced by them: an array-key by an int
     * and a string, a numeric or a scalar by each kind of value it may be. With $template_bounds, a template bounded by
     * one of these types is replaced by the kinds of its bound too
     *
     * @param non-empty-array<string, Atomic> $types
     * @return non-empty-array<string, Atomic>
     * @psalm-pure
     */
    public static function splitKinds(array $types, bool $template_bounds = false): array
    {
        $split_types = null;
        $index = 0;

        foreach ($types as $key => $type) {
            $parts = self::getKindParts(
                $template_bounds && $type instanceof TTemplateParam && $type->as->isSingleAtomic()
                    ? $type->as->getSingleAtomic()
                    : $type,
            );

            if ($parts !== null) {
                // the types before the first one that splits are kept as they are
                $split_types ??= array_slice($types, 0, $index, true);

                foreach ($parts as $part) {
                    $split_types[$part->getKey()] = $part;
                }
            } elseif ($split_types !== null) {
                $split_types[$key] = $type;
            }

            $index++;
        }

        return $split_types ?? $types;
    }

    /**
     * The types of a union, with each iterable and callable replaced by the array and the other types it may be. Next
     * to an array a callable stays whole, so that the offsets of that array are not reported as missing from the
     * callable.
     *
     * @param non-empty-array<string, Atomic> $types
     * @return non-empty-array<string, Atomic>
     */
    public static function splitIterablesAndCallables(array $types, Codebase $codebase): array
    {
        $types = self::splitIterables($types, $codebase);

        if (isset($types['array'])) {
            return $types;
        }

        $split_types = [];

        foreach ($types as $key => $type) {
            if (!$type instanceof TCallable) {
                $split_types[$key] = $type;

                continue;
            }

            foreach (self::splitCallable($type) as $part) {
                $split_types[$part->getKey()] = $part;
            }
        }

        return $split_types;
    }

    /**
     * The atomic types, with each callable replaced by the string, the array and the object it may be
     *
     * @param array<Atomic> $types
     * @return list<Atomic>
     * @psalm-pure
     */
    public static function splitCallables(array $types): array
    {
        $split_types = [];

        foreach ($types as $type) {
            if ($type instanceof TCallable) {
                array_push($split_types, ...self::splitCallable($type));
            } else {
                $split_types[] = $type;
            }
        }

        return $split_types;
    }

    /**
     * The string, the array and the object a callable may be
     *
     * @return array{TCallableString, Atomic, TCallableObject}
     * @psalm-pure
     */
    public static function splitCallable(TCallable $type): array
    {
        $from_docblock = $type->from_docblock;

        return [
            new TCallableString($from_docblock),
            TKeyedArray::makeCallable([
                new Union([new TClassString(from_docblock: $from_docblock), new TObject($from_docblock)]),
                new Union([new TNonEmptyString($from_docblock)]),
            ], from_docblock: $from_docblock),
            new TCallableObject(
                $from_docblock,
                $type->params !== null
                    || $type->return_type !== null
                    || $type->purity->getId() !== Type::getImpure()->getId()
                    ? $type
                    : null,
            ),
        ];
    }

    /**
     * Whether an iterable can't be an array, as it is intersected with an object or a template of objects
     *
     * @psalm-pure
     */
    public static function isTraversableOnly(TIterable $type): bool
    {
        return array_any(
            $type->extra_types,
            static fn(Atomic $extra): bool => $extra instanceof TNamedObject
                || $extra instanceof TObject
                || ($extra instanceof TTemplateParam
                    && $extra->as->isObjectType()),
        );
    }

    /**
     * The array and the Traversable an iterable may be
     *
     * @return non-empty-list<Atomic>
     */
    public static function splitIterable(TIterable $type, Codebase $codebase): array
    {
        $from_docblock = $type->from_docblock;
        $traversable = self::getTraversable($type);

        if (self::isTraversableOnly($type)) {
            return [$traversable];
        }

        $array_key = self::getArrayKeys($type->type_params[0], $codebase);

        // an iterable whose keys can't be array keys may still be the empty array
        if ($array_key === null) {
            return [Type::getEmptyArrayAtomic(), $traversable];
        }

        return [new TArray([$array_key, $type->type_params[1]], $from_docblock), $traversable];
    }

    /**
     * The keys of a type that can be array keys, a template keeping its name, or null if there are none
     */
    private static function getArrayKeys(Union $key, Codebase $codebase): ?Union
    {
        $array_keys = [];

        foreach ($key->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TTemplateParam) {
                $as = self::getArrayKeys($atomic->as, $codebase);

                if ($as !== null) {
                    $array_keys[] = $atomic->replaceAs($as);
                }

                continue;
            }

            $atomic_array_keys = Type::intersectUnionTypes(new Union([$atomic]), Type::getArrayKey(), $codebase);

            if ($atomic_array_keys !== null && !$atomic_array_keys->isNever()) {
                $array_keys = [...$array_keys, ...array_values($atomic_array_keys->getAtomicTypes())];
            }
        }

        return $array_keys ? TypeCombiner::combine($array_keys) : null;
    }
}
