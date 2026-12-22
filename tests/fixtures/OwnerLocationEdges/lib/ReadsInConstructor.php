<?php

namespace Edges;

trait ReadsInConstructor
{
    public function __construct()
    {
        echo $this->x;
    }
}
