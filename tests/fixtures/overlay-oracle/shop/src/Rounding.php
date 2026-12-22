<?php

declare(strict_types=1);

namespace Shop;

trait Rounding
{
    private function round(int $cents): int
    {
        return $cents - $cents % 5;
    }
}
