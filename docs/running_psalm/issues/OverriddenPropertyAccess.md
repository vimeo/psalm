# OverriddenPropertyAccess

Emitted when a property is less accessible than the same-named property in its parent class, or when it
redeclares a `readonly` property of its parent as non-readonly or the other way round

```php
<?php

class A {
    /** @var string|null */
    public $foo;
}
class B extends A {
    /** @var string|null */
    protected $foo;
}
```

It is also emitted when a property can't be read or written as the hooked property of an interface or the abstract
property of a parent class requires:

```php
<?php

interface HasId {
    public int $id { get; set; }
}

final class A implements HasId {
    public private(set) int $id = 1; // OverriddenPropertyAccess
}

final class B implements HasId {
    public function __construct(public readonly int $id) {} // OverriddenPropertyAccess
}

final class C implements HasId {
    public int $id { get => 1; } // OverriddenPropertyAccess, the set hook is missing
}

final class D implements HasId {
    public int $id = 1; // no issue
}
```
