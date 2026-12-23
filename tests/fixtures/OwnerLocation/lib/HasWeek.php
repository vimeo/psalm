<?php

namespace OwnerLocation;

trait HasWeek
{
    use HasDay;

    public function weeks(): int
    {
        return static::DAYS_PER_WEEK * 2;
    }
}
