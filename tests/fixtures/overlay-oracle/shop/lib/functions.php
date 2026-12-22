<?php

declare(strict_types=1);

namespace Shop;

function format_cents(int $cents): string
{
    return $cents . ' ct';
}
