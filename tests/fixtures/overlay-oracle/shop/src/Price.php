<?php

declare(strict_types=1);

namespace Shop;

class Price
{
    public const MIN_CENTS = 1;

    public function __construct(protected readonly int $cents)
    {
    }

    public function cents(): int
    {
        return $this->cents;
    }

    protected function rate(): int
    {
        return 100;
    }

    /** @return 0|1|2|3 */
    public function flags(): int
    {
        return 0;
    }
}
