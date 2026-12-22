<?php

namespace Edges;

final class Inits
{
    use InitHelper;

    private int $n;

    public function __construct()
    {
        $this->init();
    }
}
