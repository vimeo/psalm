<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\IssueData;
use ReflectionClass;
use ReflectionProperty;

use function is_array;
use function is_float;
use function is_string;

/**
 * What UnserializeMemoryUsageSuppressionTrait needs to know about the properties of a class: the keys
 * __unserialize() can't write as `$this->$key`, and the defaults __serialize() leaves out.
 *
 * @internal
 * @psalm-immutable
 */
final class SerializedProperties
{
    /**
     * The key of the names of the properties to unset when the object is unserialized, so that its __get() gives them
     */
    public const UNSET_KEY = "\0unset";

    /**
     * The class of an object => the special keys of the properties UnserializeMemoryUsageSuppressionTrait reads
     * (see findSpecialKeys()), most often none
     *
     * @var array<string, array<string, string|ReflectionProperty>>
     */
    public static array $special_keys = [];

    /**
     * The class of an object => the default values UnserializeMemoryUsageSuppressionTrait::__serialize() leaves
     * out (see findDefaults())
     *
     * @var array<string, array<string, mixed>>
     */
    public static array $defaults = [];

    /**
     * The class using UnserializeMemoryUsageSuppressionTrait => the keys of its properties the unserialized objects
     * share the strings of (see findSharedStringKeys()), most often none
     *
     * @var array<string, list<string>>
     */
    public static array $shared_string_keys = [];

    /**
     * A string => the copy of it the unserialized objects share
     *
     * @var array<string, string>
     */
    public static array $shared_strings = [];

    /**
     * $properties with the strings $keys hold replaced by the copies other unserialized objects hold
     *
     * unserialize() makes a new copy of each string (igbinary shares them only within one payload): without this,
     * each location the workers send, or a cache gives back, holds its own copy of its file's path. The copies are
     * kept for the whole run.
     *
     * @param array<string, mixed> $properties
     * @param list<string> $keys
     * @return array<string, mixed>
     * @psalm-mutation-free
     */
    public static function shareStrings(array $properties, array $keys): array
    {
        foreach ($keys as $key) {
            if (isset($properties[$key]) && is_string($properties[$key])) {
                /** @psalm-suppress ImpureStaticProperty Used for caching */
                $properties[$key] = self::$shared_strings[$properties[$key]] ??= $properties[$key];
            }
        }

        return $properties;
    }

    /**
     * The keys of the properties of $class that hold few distinct strings, held by many objects
     *
     * @return list<string>
     * @psalm-pure
     */
    public static function findSharedStringKeys(string $class): array
    {
        return match ($class) {
            CodeLocation::class => ['file_path', 'file_name'],
            IssueData::class => ['file_path', 'file_name', 'type', 'link', 'severity', 'analyzed_file'],
            default => [],
        };
    }

    /**
     * Key in `(array) $object` => the name of the property when $scope can write it, else the property
     *
     * A private or readonly property of a class other than $scope can only be written from that class, or by
     * reflection.
     *
     * @param class-string $class the class of the object
     * @param class-string $scope the class whose method writes the properties
     * @return array<string, string|ReflectionProperty>
     * @psalm-mutation-free
     */
    public static function findSpecialKeys(string $class, string $scope): array
    {
        $special_keys = [];

        foreach (self::findProperties($class) as $key => $property) {
            if ($property->getDeclaringClass()->name !== $scope
                && ($property->isPrivate() || $property->isReadOnly())
            ) {
                $special_keys[$key] = $property;
            } elseif ($key !== $property->name) {
                $special_keys[$key] = $property->name;
            }
        }

        return $special_keys;
    }

    /**
     * Key in `(array) $object` => the default value of the property, for the properties that have one
     *
     * An unserialized object starts with these values, so a property that still holds its default need not be
     * serialized. Float defaults are left out: `-0.0 === 0.0`.
     *
     * @param class-string $class
     * @return array<string, mixed>
     * @psalm-mutation-free
     */
    public static function findDefaults(string $class): array
    {
        $defaults = [];

        foreach (self::findProperties($class) as $key => $property) {
            if (!$property->hasDefaultValue()) {
                continue;
            }

            /** @psalm-suppress MixedAssignment */
            $default = $property->getDefaultValue();

            if (!self::holdsFloat($default)) {
                /** @psalm-suppress MixedAssignment */
                $defaults[$key] = $default;
            }
        }

        return $defaults;
    }

    /**
     * Key in `(array) $object` => the non-static property it holds
     *
     * The key of a private property holds its class, of a protected one `*`.
     *
     * @param class-string $class
     * @return array<string, ReflectionProperty>
     * @psalm-mutation-free
     */
    private static function findProperties(string $class): array
    {
        $properties = [];

        // A class's own declaration of a property comes before its parents' ones
        for ($reflection = new ReflectionClass($class); $reflection; $reflection = $reflection->getParentClass()) {
            foreach ($reflection->getProperties() as $property) {
                $declaring_class = $property->getDeclaringClass()->name;

                if ($property->isStatic() || $declaring_class !== $reflection->name) {
                    continue;
                }

                $name = $property->name;
                $key = match (true) {
                    $property->isPrivate() => "\0" . $declaring_class . "\0" . $name,
                    $property->isProtected() => "\0*\0" . $name,
                    default => $name,
                };

                $properties[$key] ??= $property;
            }
        }

        return $properties;
    }

    /**
     * @psalm-pure
     */
    private static function holdsFloat(mixed $value): bool
    {
        if (is_float($value)) {
            return true;
        }

        if (is_array($value)) {
            /** @psalm-suppress MixedAssignment */
            foreach ($value as $item) {
                if (self::holdsFloat($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}
