<?php

declare(strict_types=1);

namespace Shop;

final class Checkout
{
    public function addDiscount(Factory $factory, Cart $cart): void
    {
        $cart->add('discount', $factory->make());
    }

    public function discountCents(Factory $factory): int
    {
        return $factory->make()->cents();
    }
}
