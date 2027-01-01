<?php

declare(strict_types=1);

namespace Psalm\Storage;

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
        return (self::class === FunctionLikeParameter::class ? PackedPropertiesMap::PARAMETER : PackedPropertiesMap::FUNCTION_LIKE)[$name] ?? null;
    }

    public function __get(string $name): mixed
    {
        $packed = self::packed($name) ?? throw new \Error('Undefined property: ' . static::class . '::$' . $name);

        if (!is_array($packed)) {
            return ($this->flags & $packed) !== 0;
        }

        static $defaults = [];
        [$group, $class] = $packed;

        return ($this->$group ?? ($defaults[$class] ??= new $class()))->$name;
    }

    public function __set(string $name, mixed $value): void
    {
        $packed = self::packed($name) ?? throw new \Error('Undefined property: ' . static::class . '::$' . $name);

        if (is_array($packed)) {
            $this->{$packed[2]}($name, $value);
        } else {
            $this->setFlag($packed, $value);
        }
    }

    public function __isset(string $name): bool
    {
        return self::packed($name) !== null && $this->__get($name) !== null;
    }
}
