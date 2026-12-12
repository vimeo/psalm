<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Closure;
use ReflectionClass;

use function assert;
use function get_object_vars;
use function is_array;
use function is_object;
use function method_exists;
use function spl_object_id;

/**
 * Stores the objects of the cached statements as arrays: an object that `unserialize()` or `igbinary_unserialize()`
 * creates builds a table of its properties and keeps it (https://github.com/php/php-src/issues/10126), which takes
 * more memory than the node itself. One built back from its array has none.
 *
 * An object stored as an array holds its class under the key "\0", which no other array of the statements has. A
 * value is stored with its objects as they are if one of them is reached twice (a shared node, or a cycle such as a
 * parent attribute), since arrays would copy it, or if one of them serializes itself, defines __clone(), or has
 * private properties of a parent class.
 *
 * @internal
 */
final class ParserCacheNodes
{
    private const CLASS_KEY = "\0";

    /** @var array<class-string, (Closure(object): array<string, mixed>)|false> */
    private static array $readers = [];

    /** @var array<class-string, list{object, Closure(object, array<string, mixed>): void}> */
    private static array $builders = [];

    /** @var array<int, true> the objects toArrays() reached, by id */
    private static array $reached = [];

    /** Whether toArrays() met an object that its value must keep as it is */
    private static bool $keep_objects = false;

    public static function toArrays(mixed $value): mixed
    {
        self::$reached = [];
        self::$keep_objects = false;
        try {
            return self::chooseEncoded(self::encode($value), $value);
        } finally {
            self::$reached = [];
        }
    }

    private static function chooseEncoded(mixed $encoded, mixed $value): mixed
    {
        return self::$keep_objects ? $value : $encoded;
    }

    private static function encode(mixed $value): mixed
    {
        if (is_array($value)) {
            /** @psalm-suppress MixedAssignment */
            foreach ($value as $key => $item) {
                if (self::$keep_objects) {
                    return $value;
                }
                if (is_array($item) || is_object($item)) {
                    $value[$key] = self::encode($item);
                }
            }

            return $value;
        }

        if (!is_object($value)) {
            return $value;
        }

        $id = spl_object_id($value);
        $class = $value::class;
        $reader = self::$readers[$class] ??= self::makeReader($class);
        if ($reader === false || isset(self::$reached[$id])) {
            self::$keep_objects = true;

            return $value;
        }
        self::$reached[$id] = true;

        $properties = $reader($value);
        /** @psalm-suppress MixedAssignment */
        foreach ($properties as $key => $item) {
            if (self::$keep_objects) {
                return $value;
            }
            if (is_array($item) || is_object($item)) {
                $properties[$key] = self::encode($item);
            }
        }
        $properties[self::CLASS_KEY] = $class;

        return $properties;
    }

    public static function fromArrays(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        /** @psalm-suppress MixedAssignment */
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::fromArrays($item);
            }
        }

        if (!isset($value[self::CLASS_KEY])) {
            return $value;
        }

        /** @var class-string $class */
        $class = $value[self::CLASS_KEY];
        unset($value[self::CLASS_KEY]);

        [$prototype, $write] = self::$builders[$class] ??= self::makeBuilder($class);

        $object = clone $prototype;
        /** @var array<string, mixed> $value */
        $write($object, $value);

        return $object;
    }

    /**
     * @param class-string $class
     * @return list{object, Closure(object, array<string, mixed>): void}
     */
    private static function makeBuilder(string $class): array
    {
        $write = Closure::bind(
            static function (object $object, array $properties): void {
                /** @psalm-suppress MixedAssignment */
                foreach ($properties as $key => $item) {
                    $object->$key = $item;
                }
            },
            null,
            $class,
        );
        assert($write !== null);

        return [(new ReflectionClass($class))->newInstanceWithoutConstructor(), $write];
    }

    /**
     * @param class-string $class
     * @return (Closure(object): array<string, mixed>)|false
     * @psalm-pure
     */
    private static function makeReader(string $class): Closure|false
    {
        if (method_exists($class, '__serialize')
            || method_exists($class, '__clone')
            || method_exists($class, '__sleep')
            || method_exists($class, '__unserialize')
            || method_exists($class, '__wakeup')
        ) {
            return false;
        }

        $reflection = new ReflectionClass($class);
        if ($reflection->isInternal() || $reflection->isEnum()) {
            return false;
        }
        for ($parent = $reflection->getParentClass(); $parent; $parent = $parent->getParentClass()) {
            foreach ($parent->getProperties() as $property) {
                if ($property->isPrivate() && !$property->isStatic()) {
                    return false;
                }
            }
        }

        /** @var Closure(object): array<string, mixed> */
        return Closure::bind(static fn(object $object): array => get_object_vars($object), null, $class);
    }
}
