<?php

namespace StubPseudoMethod;

/**
 * @method static mixed transaction(\Closure $closure)
 * @method static string untouched()
 * @method mixed run(\Closure $closure)
 * @method string untouchedOnInstance()
 * @method string instanceByStatic()
 * @method static string staticByInstance()
 * @method static string notPublic()
 * @method string secret()
 * @method static non-empty-string inherited()
 * @method static non-empty-string notInStub()
 */
class DB extends Facade
{
    public static function notInStub(): string
    {
        return 'a';
    }

    public function __invoke(): int
    {
        return 1;
    }

    public static function options(): array
    {
        return ['callback' => new ChildDB()];
    }
}

class ChildDB extends DB
{
}

trait Greets
{
    public function greet(): int
    {
        return 1;
    }
}

class GreetingDB extends DB
{
    use Greets {
        greet as hello;
    }

    /** @return numeric-string */
    public static function inherited(): string
    {
        return '1';
    }
}
