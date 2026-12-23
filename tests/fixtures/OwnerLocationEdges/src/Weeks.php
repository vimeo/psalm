<?php

namespace Edges;

trait Weeks
{
    public function weeks(): int
    {
        return static::DAYS * 2;
    }
}
