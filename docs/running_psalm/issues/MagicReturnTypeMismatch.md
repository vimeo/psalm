# MagicReturnTypeMismatch

Emitted when `__get()` returns, for the name of a property declared with `@property` or `@property-read`, a value that is not of the type of that property.

```php
<?php
/**
 * @property string $name
 */
final class User {
    public function __get(string $property): mixed {
        if ($property === 'name') {
            return false; // MagicReturnTypeMismatch
        }

        return null;
    }
}
```

## How to fix

Return a value of the declared type, or change the type in the `@property` annotation.
