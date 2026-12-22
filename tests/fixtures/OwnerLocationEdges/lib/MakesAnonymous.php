<?php

namespace Edges;

trait MakesAnonymous
{
    public function make(): object
    {
        return new class {
            public int $n;

            public function __construct()
            {
                echo $this->n;
            }
        };
    }
}
