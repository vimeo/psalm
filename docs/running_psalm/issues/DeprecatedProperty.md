# DeprecatedProperty

Emitted when getting/setting a deprecated property of a given class

```php
<?php

class A {
    /**
     * @deprecated
     * @var ?string
     */
    public $foo;
}
(new A())->foo = 5;
```

Redeclaring a deprecated property is reported too, unless the redeclared property is deprecated as well:

```php
<?php

class A {
    /** @deprecated */
    public ?string $foo = null;
}

class B extends A {
    public ?string $foo = "b"; // DeprecatedProperty
}
```

## Why this is bad

The `@deprecated` tag is normally indicative of code that will stop working in the near future.

## How to fix

Don’t use the deprecated property.
