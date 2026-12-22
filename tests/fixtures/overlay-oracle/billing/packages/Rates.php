<?php

namespace Rates;

final class Rates
{
    // PHP raises a deprecation when it compiles this, once in a process
    public function convert($rate = 1, $cents): int
    {
        return (int) ($rate * $cents);
    }
}
