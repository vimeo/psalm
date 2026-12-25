<?php

namespace Polyfill\Intl;

/**
 * @internal
 */
abstract class IntlDateFormatter
{
    public function __construct(?string $locale, ?int $dateType, ?int $timeType)
    {
    }

    public function format(int $timestamp): string|false
    {
        return '';
    }
}

