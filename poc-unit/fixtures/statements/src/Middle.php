<?php

abstract class Middle
{
    protected function first(string $job): string
    {
        return $this->clean(explode('@', $job)[0]);
    }

    protected function clean(string $name): string
    {
        return trim($name);
    }
}
