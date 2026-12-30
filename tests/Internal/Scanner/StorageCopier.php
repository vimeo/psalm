<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Scanner;

use Psalm\CodeLocation;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Union;
use ReflectionClass;

use function array_any;
use function is_a;
use function is_array;
use function is_object;
use function spl_object_id;

/**
 * Copies the storages of a stub, sharing the immutable objects they hold: most are types and locations, and
 * unserializing them all for each test case takes far longer.
 */
final class StorageCopier
{
    private const IMMUTABLE_CLASSES = [
        Atomic::class,
        CodeLocation::class,
        MethodIdentifier::class,
        Union::class,
    ];

    /** @var array<class-string, bool> */
    private static array $is_immutable = [];

    /** @var array<int, list<string>> the id of an original object => its properties that hold an object to copy */
    private array $properties_to_copy = [];

    /** @var array<int, object> the id of an original object => its copy */
    private array $copies = [];

    /**
     * @param array{FileStorage, array<string, ClassLikeStorage>} $storages never changed, so the ids stay the same
     */
    public function __construct(private readonly array $storages)
    {
    }

    /**
     * @return array{FileStorage, array<string, ClassLikeStorage>}
     */
    public function copy(): array
    {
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
        if (self::isImmutable($object)) {
            return $object;
        }

        $id = spl_object_id($object);
        if (isset($this->copies[$id])) {
            return $this->copies[$id];
        }

        $copy = clone $object;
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
            : is_object($value) && !self::isImmutable($value);
    }

    /**
     * The classes that can't be cloned are the enums and those of ImmutableNonCloneableTrait
     */
    private static function isImmutable(object $object): bool
    {
        return self::$is_immutable[$object::class] ??= !(new ReflectionClass($object))->isCloneable()
            || array_any(
                self::IMMUTABLE_CLASSES,
                static fn(string $class): bool => is_a($object, $class),
            );
    }
}
