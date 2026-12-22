<?php

declare(strict_types=1);

namespace Shop;

final class Discount extends Price
{
    use Rounding;

    public function discounted(): int
    {
        return $this->round($this->cents * $this->rate());
    }
}
