<?php

declare(strict_types=1);

namespace Billing;

final class Services
{
    public const TIMEOUT = 5;

    public static function rates(): object
    {
        return new \stdClass();
    }

    public static function convert(int $cents): int
    {
        return self::rates()->convert(1, $cents);
    }
}
