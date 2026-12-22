<?php

declare(strict_types=1);

namespace Shop;

final class Factory
{
    public function make(): Discount
    {
        return new Discount(1);
    }
}
