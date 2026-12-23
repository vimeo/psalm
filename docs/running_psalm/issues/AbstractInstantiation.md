# AbstractInstantiation

Emitted when an attempt is made to instantiate an abstract class:

```php
<?php

abstract class A {}
new A();
```

It is also emitted when a static method using `new static` is called on an abstract class, where `static` is that class:

```php
<?php

abstract class A {
    final public function __construct() {}

    public static function create(): static {
        return new static();
    }
}

final class B extends A {}

B::create(); // no issue
A::create(); // AbstractInstantiation
```
