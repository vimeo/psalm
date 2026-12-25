<?php

namespace StubPseudoMethod;

abstract class Store
{
    /** @param array<mixed> $arguments */
    public static function __callStatic(string $name, array $arguments): mixed
    {
        return null;
    }
}

/**
 * @method static mixed remember(\Closure $closure)
 * @method static string taggedInBoth()
 * @method string taggedInBothOnInstance()
 */
class Cache extends Store
{
    public static function declaredInBoth(): string
    {
        return '';
    }

    public static function notInStub(): int
    {
        return 1;
    }
}
