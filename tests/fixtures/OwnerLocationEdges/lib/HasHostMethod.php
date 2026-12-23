<?php

namespace Edges;

trait HasHostMethod
{
    public function count(): int
    {
        return $this->hostCount();
    }
}
