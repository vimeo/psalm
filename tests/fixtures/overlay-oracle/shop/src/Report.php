<?php

declare(strict_types=1);

namespace Shop;

final class Report
{
    /** @return 10 */
    public function rows(): int
    {
        return SHOP_MAX_ROWS;
    }

    public function money(): Money
    {
        return new Money(1);
    }

    public function isGift(Price $price): bool
    {
        return $price->flags() === 1;
    }

    public function tax(): int
    {
        return Tax::rate();
    }
}
