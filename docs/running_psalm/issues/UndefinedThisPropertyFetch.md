# UndefinedThisPropertyFetch

Emitted when getting a property for an object in one of that object’s methods when no such property exists

```php
<?php

class A {
    function foo() {
        echo $this->foo;
    }
}
```

In a class with `__get()`, Psalm reports [UndefinedMagicPropertyFetch](UndefinedMagicPropertyFetch.md) instead:

```php
<?php

class B {
    public function __get(string $name): string {
        return $name;
    }

    public function bar(): void {
        echo $this->foo; // UndefinedMagicPropertyFetch
    }
}
```
