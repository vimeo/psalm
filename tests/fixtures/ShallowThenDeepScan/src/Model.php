<?php

namespace ShallowThenDeep;

const FLAGS = ENT_QUOTES;

function helper(): void
{
}

final class Model
{
    public function render(string $s): string
    {
        return htmlspecialchars($s, \ShallowThenDeep\FLAGS);
    }
}
