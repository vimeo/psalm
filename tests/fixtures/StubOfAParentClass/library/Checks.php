<?php

declare(strict_types=1);

namespace Library;

trait Checks
{
    /**
     * @psalm-assert-if-true int $value
     */
    public function check(mixed $value): bool
    {
        return \is_int($value);
    }
}
