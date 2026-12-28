<?php

declare(strict_types=1);

namespace Library;

class Base
{
    use Checks;

    /** @var string */
    public const FORMAT = 'xml';
}

class Child extends Base
{
}

function describe(Base $base): string
{
    return $base::class;
}
