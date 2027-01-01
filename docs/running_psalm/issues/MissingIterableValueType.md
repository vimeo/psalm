# MissingIterableValueType

Emitted when the config flag [`reportMissingIterableValueType`](../configuration.md#reportmissingiterablevaluetype) is set to `true` and the declared type of a parameter, a return value or a property has an `array`, a `list` or an `iterable` without the type of its values. Closures, `@param-out`, `@property`, `@method` and type aliases imported with `@psalm-import-type` are not checked. A type taken from an overridden method or property is reported where the parent class declares it.

```php
<?php // reportMissingIterableValueType="true"
function a(array $a): void {} // MissingIterableValueType

/** @param array<string> $a */
function b(array $a): void {} // no issue

/** @param array<mixed> $a */
function c(array $a): void {} // no issue
```

## How to fix

Write the type of the values in the docblock, or `mixed` if they can be anything.
