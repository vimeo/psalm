<?php

namespace Edges;

trait OwnTypes
{
    private int $n = 0;

    /** @var list<int> */
    private array $ints = [];

    private string $s = '';

    public function setN(string $n): void
    {
        $this->n = $n;
    }

    /** @param array<int> $ints */
    public function setInts(array $ints): void
    {
        $this->ints = $ints;
    }

    public function setS(?string $s): void
    {
        $this->s = $s;
    }
}
