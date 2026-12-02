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
