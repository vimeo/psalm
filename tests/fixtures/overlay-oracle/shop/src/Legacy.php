<?php

declare(strict_types=1);

namespace Shop;

final class Legacy
{
    public function id(int $id): string
    {
        return $id;
    }

    public function name(): string
    {
        return 'legacy';
    }

    public function warmUp(Price $price): int
    {
        $price->preload();

        return $price->cents();
    }
}
