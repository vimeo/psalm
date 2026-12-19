<?php

namespace Framework;

/** @psalm-taint-source-params sql except show */
abstract class Controller
{
    public function callAction(string $method, array $parameters): void
    {
    }
}
