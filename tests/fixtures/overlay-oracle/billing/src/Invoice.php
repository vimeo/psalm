<?php

declare(strict_types=1);

namespace Billing;

final class Invoice
{
    public function total(int $cents): int
    {
        return Services::rates()->convert(1, $cents);
    }

    public function label(int $cents): string
    {
        return Services::rates()->convert(1, $cents);
    }
}
