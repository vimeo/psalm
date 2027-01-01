<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Error;

use function is_array;

/**
 * The former names of the packed properties, for the plugins of the proof of concept
 *
 * @internal
 */
trait PackedPropertiesCompat
{
    private static function packed(string $name): int|array|null
    {
        return PackedPropertiesMap::BY_CLASS[self::class][$name] ?? null;
    }

    /**
     * By reference, for `$storage->name[] = $value`: it creates the group of a grouped property, as a read and a write
     * look the same here
     */
    public function &__get(string $name): mixed
    {
        $packed = self::packed($name) ?? throw new Error('Undefined property: ' . static::class . '::$' . $name);

        if (!is_array($packed)) {
            $value = ($this->flags & $packed) !== 0;

            return $value;
        }

        [$group, $class, $setter] = $packed;

        if ($setter === null) {
            $value = ($this->$group ?? new $class())->$name;

            return $value;
        }

        $this->$group ??= new $class();

        return $this->$group->$name;
    }

    public function __set(string $name, mixed $value): void
    {
        $packed = self::packed($name) ?? throw new Error('Undefined property: ' . static::class . '::$' . $name);

        if (!is_array($packed)) {
            $this->setFlag($packed, $value);
        } elseif ($packed[2] !== null) {
            $this->{$packed[2]}($name, $value);
        } else {
            throw new Error('Cannot modify readonly property ' . static::class . '::$' . $name);
        }
    }

    public function __isset(string $name): bool
    {
        $packed = self::packed($name);

        return $packed !== null && (!is_array($packed) || ($this->{$packed[0]} ?? new $packed[1]())->$name !== null);
    }
}
