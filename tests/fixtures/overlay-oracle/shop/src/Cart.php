<?php

declare(strict_types=1);

namespace Shop;

final class Cart
{
    /** @var array<string, Price> */
    private array $prices = [];

    public function add(string $name, Price $price): void
    {
        $this->prices[$name] = $price;
    }

    public function centsOf(string $name): int
    {
        $price = $this->prices[$name] ?? null;

        if ($price === null) {
            throw new \OutOfBoundsException($name);
        }

        return $price->cents();
    }

    /** @return positive-int */
    public function minimum(): int
    {
        return Price::MIN_CENTS;
    }

    /** @return positive-int */
    public function step(): int
    {
        return 1;
    }

    public function label(string $name): string
    {
        return format_cents($this->centsOf($name));
    }
}
