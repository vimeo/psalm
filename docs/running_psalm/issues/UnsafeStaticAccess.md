# UnsafeStaticAccess

Emitted when a private constant, property or method of a class that can be extended is used through `static::`

```php
<?php

class A {
    private const X = 1;

    public function x(): int {
        return static::X; // UnsafeStaticAccess
    }
}
```

`static::` is the class the method is called on, and a private member belongs to the class that declares it: a subclass has no `X`, so `(new B())->x()` fails with `Undefined constant B::X` when `B extends A`. A private property or method fails when the subclass declares its own.

Use `self::`, or make the class `final`.
