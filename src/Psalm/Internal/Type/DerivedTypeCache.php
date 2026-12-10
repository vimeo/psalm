<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Internal\TypeVisitor\ContainsTypeVariableVisitor;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;
use WeakMap;

/**
 * What immutable types derive from themselves, kept by object: a clone starts without it, and it is neither
 * serialized nor compared. The results also depend on the config and the plugins (string interpreters), so it is
 * cleared when they change. A type holding a type variable isn't kept: the bounds of the variable may hold the type it
 * is derived from, and before PHP 8.3 a WeakMap never frees an entry whose value leads back to its key.
 *
 * @internal
 */
final class DerivedTypeCache
{
    /**
     * What TKeyedArray::getGenericValueType() returns, by $possibly_undefined
     *
     * @var ?WeakMap<TKeyedArray, array<int, Union>>
     */
    private static ?WeakMap $generic_value_types = null;

    /**
     * What TKeyedArray::getGenericArrayType() returns without a list variable
     *
     * @var ?WeakMap<TKeyedArray, TArray>
     */
    private static ?WeakMap $generic_array_types = null;

    /**
     * What TGenericObject::getKey() returns, by $include_extra
     *
     * @var ?WeakMap<TGenericObject, array<int, string>>
     */
    private static ?WeakMap $generic_object_keys = null;

    /**
     * @psalm-capabilities write-caches
     */
    public static function clear(): void
    {
        self::$generic_value_types = null;
        self::$generic_array_types = null;
        self::$generic_object_keys = null;
    }

    /**
     * @psalm-capabilities read-globals
     */
    public static function getGenericValueType(TKeyedArray $shape, bool $possibly_undefined): ?Union
    {
        return self::$generic_value_types[$shape][(int) $possibly_undefined] ?? null;
    }

    /**
     * @psalm-capabilities read-globals|write-caches
     */
    public static function setGenericValueType(TKeyedArray $shape, bool $possibly_undefined, Union $type): void
    {
        if (self::holdsTypeVariable($type)) {
            return;
        }

        if (self::$generic_value_types === null) {
            /** @var WeakMap<TKeyedArray, array<int, Union>> */
            self::$generic_value_types = new WeakMap();
        }

        $types = self::$generic_value_types[$shape] ?? [];
        $types[(int) $possibly_undefined] = $type;
        self::$generic_value_types[$shape] = $types;
    }

    /**
     * @psalm-capabilities read-globals
     */
    public static function getGenericArrayType(TKeyedArray $shape): ?TArray
    {
        return self::$generic_array_types[$shape] ?? null;
    }

    /**
     * @psalm-capabilities read-globals|write-caches
     */
    public static function setGenericArrayType(TKeyedArray $shape, TArray $type): void
    {
        if (self::holdsTypeVariable($type)) {
            return;
        }

        if (self::$generic_array_types === null) {
            /** @var WeakMap<TKeyedArray, TArray> */
            self::$generic_array_types = new WeakMap();
        }

        self::$generic_array_types[$shape] = $type;
    }

    /**
     * @psalm-capabilities read-globals
     */
    public static function getGenericObjectKey(TGenericObject $object, bool $include_extra): ?string
    {
        return self::$generic_object_keys[$object][(int) $include_extra] ?? null;
    }

    /**
     * @psalm-capabilities read-globals|write-caches
     */
    public static function setGenericObjectKey(TGenericObject $object, bool $include_extra, string $key): void
    {
        if (self::$generic_object_keys === null) {
            /** @var WeakMap<TGenericObject, array<int, string>> */
            self::$generic_object_keys = new WeakMap();
        }

        $keys = self::$generic_object_keys[$object] ?? [];
        $keys[(int) $include_extra] = $key;
        self::$generic_object_keys[$object] = $keys;
    }

    /**
     * @psalm-pure
     */
    private static function holdsTypeVariable(TypeNode $type): bool
    {
        $visitor = new ContainsTypeVariableVisitor();
        $visitor->traverse($type);

        return $visitor->matches();
    }
}
