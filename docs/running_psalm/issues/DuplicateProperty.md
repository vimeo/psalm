# DuplicateProperty

Emitted when a class property is defined twice, or when a class and a trait it uses (or two of its traits)
declare the same property differently: PHP requires the same visibility, `static` and `readonly` modifiers, type
and default value.

```php
<?php

class Foo
{
    public int $foo;
    public string $foo;
}

class Bar
{
    public int $bar;
    public static string $bar;
}

trait HasCount
{
    protected int $count = 0;
}

class Counter
{
    use HasCount;

    protected string $count = ''; // not the type the trait declares
}
```
