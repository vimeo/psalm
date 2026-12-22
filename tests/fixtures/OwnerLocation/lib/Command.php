<?php

namespace OwnerLocation;

abstract class Command extends Task
{
    protected ?string $name;

    public function __construct()
    {
        parent::__construct();
        $this->configure($this->name);
    }

    private function configure(string $name): void
    {
        echo $name;
    }
}
