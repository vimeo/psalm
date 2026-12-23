<?php

namespace OwnerLocation;

trait HasDay
{
    public function dayName(): string
    {
        return static::DAY_NAME;
    }
}
