# UndefinedThisPropertyAssignment

Emitted when assigning a property on an object in one of that object’s methods when no such property exists

```php
<?php

class A {
    function foo() {
        $this->foo = "bar";
    }
}
```

In a class with `__set()`, Psalm reports [UndefinedMagicPropertyAssignment](UndefinedMagicPropertyAssignment.md) instead:

```php
<?php

class B {
    public function __set(string $name, string $value): void {}

    public function bar(): void {
        $this->foo = "bar"; // UndefinedMagicPropertyAssignment
    }
}
```
