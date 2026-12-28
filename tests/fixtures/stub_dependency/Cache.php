<?php

namespace StubDependency;

abstract class Store {}

interface Contract {}

class Cache extends Store implements Contract
{
    public static function declared(): string
    {
        return 'a';
    }
}
