<?php

namespace Edges;

trait InitHelper
{
    private function init(): void
    {
        $this->n = static::START;
    }
}
