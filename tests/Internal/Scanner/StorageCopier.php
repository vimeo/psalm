<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Scanner;

use LogicException;
use Psalm\CodeLocation;
use Psalm\Internal\LocationDetails;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\TypeAlias\InlineTypeAlias;
use Psalm\Internal\Type\TypeAlias\LinkableTypeAlias;
use Psalm\Storage\Assertion;
use Psalm\Storage\AttributeStorage;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Union;
use ReflectionClass;
use ReflectionProperty;
use UnitEnum;

use function array_any;
use function is_a;
use function is_array;
use function is_object;
use function serialize;
use function spl_object_id;

/**
 * Copies the storages of a stub, sharing the types, the locations and the other objects of SHARED_CLASSES: they are
 * most of the objects, and unserializing them all for each test case takes far longer.
 *
 * The analysis changes nothing of the shared objects but their CACHES, which each copy resets.
 */
final class StorageCopier
{
    private const SHARED_CLASSES = [
        Assertion::class,
        Atomic::class,
        AttributeStorage::class,
        CodeLocation::class,
        InlineTypeAlias::class,
        LinkableTypeAlias::class,
        MethodIdentifier::class,
        Union::class,
        UnitEnum::class,
        UnresolvedConstantComponent::class,
    ];

    /** The properties of the shared objects that are written after the scan */
    private const CACHES = [
        Atomic::class => ['checked'],
        CodeLocation::class => ['details'],
        LocationDetails::class => ['located_code'],
        Union::class => ['flags', 'exact_id', 'id'],
    ];

    /** @var array<class-string, bool> */
    private static array $is_shared = [];

    /** @var array<class-string, array<string, ReflectionProperty>> those of CACHES */
    private static array $properties = [];

    /** @var array<int, list<string>> the id of an original object => its properties that hold an object to copy */
    private array $properties_to_copy = [];

    /** @var array<int, object> the id of an original object => its copy */
    private array $copies = [];

    /**
     * The shared objects with the same first values of their caches, together
     *
     * @var array<string, array{class-string, array<string, mixed>, list<object>}>
     */
    private array $caches = [];

    /**
     * @param array{FileStorage, array<string, ClassLikeStorage>} $storages only their caches change, so the ids stay
     *                                                                      the same
     */
    public function __construct(private readonly array $storages)
    {
        $seen = [];
        $this->findCaches($storages, $seen);
    }

    /**
     * @return array{FileStorage, array<string, ClassLikeStorage>}
     */
    public function copy(): array
    {
        $this->resetCaches();
        $this->copies = [];
        /** @var array{FileStorage, array<string, ClassLikeStorage>} $storages */
        $storages = $this->copyArray($this->storages);
        $this->copies = [];

        return $storages;
    }

    private function copyArray(array $values): array
    {
        $copy = $values;

        /** @var mixed $value */
        foreach ($values as $key => $value) {
            if (is_object($value)) {
                $copy[$key] = $this->copyObject($value);
            } elseif (is_array($value) && $value !== []) {
                $copy[$key] = $this->copyArray($value);
            }
        }

        return $copy;
    }

    private function copyObject(object $object): object
    {
        if (self::isShared($object)) {
            return $object;
        }

        $id = spl_object_id($object);
        if (isset($this->copies[$id])) {
            return $this->copies[$id];
        }

        $copy = self::cloneObject($object);
        $this->copies[$id] = $copy;

        // a property that isn't public would fail here, instead of being shared
        foreach ($this->properties_to_copy[$id] ??= self::findPropertiesToCopy($object) as $name) {
            /** @var mixed $value */
            $value = $object->{$name};
            $copy->{$name} = is_array($value) ? $this->copyArray($value) : $this->copyObject((object) $value);
        }

        return $copy;
    }

    /**
     * @return list<string>
     */
    private static function findPropertiesToCopy(object $object): array
    {
        $names = [];

        /** @var mixed $value */
        foreach ((array) $object as $name => $value) {
            if (self::holdsMutableObject($value)) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    private static function holdsMutableObject(mixed $value): bool
    {
        return is_array($value)
            ? array_any($value, self::holdsMutableObject(...))
            : is_object($value) && !self::isShared($value);
    }

    private static function isShared(object $object): bool
    {
        return self::$is_shared[$object::class] ??= array_any(
            self::SHARED_CLASSES,
            static fn(string $class): bool => is_a($object, $class),
        );
    }

    private static function cloneObject(object $object): object
    {
        if ((new ReflectionClass($object))->isCloneable()) {
            return clone $object;
        }

        // its types are written when the constant is resolved
        if ($object instanceof ClassConstantStorage) {
            $copy = (new ReflectionClass(ClassConstantStorage::class))->newInstanceWithoutConstructor();
            $copy->__unserialize((array) $object);

            return $copy;
        }

        throw new LogicException(
            $object::class . ' can\'t be cloned: copy it another way, or share it if it never changes',
        );
    }

    /**
     * @param array<int, true> $seen the ids of the objects already visited
     */
    private function findCaches(array $values, array &$seen): void
    {
        /** @var mixed $value */
        foreach ($values as $value) {
            if (is_array($value)) {
                $this->findCaches($value, $seen);
            } elseif (is_object($value) && !isset($seen[spl_object_id($value)])) {
                $seen[spl_object_id($value)] = true;
                $this->addCaches($value);
                $this->findCaches((array) $value, $seen);
            }
        }
    }

    private function addCaches(object $object): void
    {
        foreach (self::CACHES as $class => $names) {
            if (!$object instanceof $class) {
                continue;
            }

            $values = [];
            foreach ($names as $name) {
                /** @var mixed $value */
                $value = self::getProperty($class, $name)->getValue($object);

                // the analysis only fills such a cache when it is null, and each object must keep its own
                if (!is_object($value)) {
                    /** @var mixed */
                    $values[$name] = $value;
                }
            }

            $key = $class . serialize($values);
            $this->caches[$key] ??= [$class, $values, []];
            $this->caches[$key][2][] = $object;
        }
    }

    private function resetCaches(): void
    {
        foreach ($this->caches as [$class, $values, $objects]) {
            /** @var mixed $value */
            foreach ($values as $name => $value) {
                $property = self::getProperty($class, $name);

                foreach ($objects as $object) {
                    $property->setValue($object, $value);
                }
            }
        }
    }

    /**
     * @param class-string $class
     */
    private static function getProperty(string $class, string $name): ReflectionProperty
    {
        return self::$properties[$class][$name] ??= new ReflectionProperty($class, $name);
    }
}
