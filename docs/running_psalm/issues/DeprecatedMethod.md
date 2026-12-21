# DeprecatedMethod

Emitted when calling a deprecated method on a given class:

```php
<?php

class A {
    /** @deprecated */
    public function foo() : void {}
}
(new A())->foo();
```

Creating an object calls its constructor:

```php
<?php

class A {
    /** @deprecated */
    public function __construct() {}
}

new A(); // DeprecatedMethod
```

Overriding a deprecated method is reported too, unless the override is deprecated as well:

```php
<?php

class A {
    /** @deprecated */
    public function foo() : void {}
}

class B extends A {
    public function foo() : void {} // DeprecatedMethod
}
```

Psalm also reports the builtin methods PHP deprecates, whatever PHP version you analyse:

```php
<?php

function sortItems(ArrayIterator $items, SplFileObject $file): void {
    $items->asort(); // DeprecatedMethod
    $row = $file->fgetcsv(); // DeprecatedMethod: use fgetcsv() on a stream instead
}
```

## Why this is bad

The `@deprecated` tag is normally indicative of code that will stop working in the near future.

## How to fix

Don’t use the deprecated method.
