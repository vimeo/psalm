# MissingTypeArguments

Emitted when the config flag [`reportMissingTypeArguments`](../configuration.md#reportmissingtypearguments) is set to `true` and the declared type of a parameter, a return value or a property names a [templated class](../../annotating_code/templated_annotations.md) without its type arguments. Closures, `@param-out`, `@property`, `@method` and type aliases imported with `@psalm-import-type` are not checked. A type taken from an overridden method is reported where that method declares it.

```php
<?php // reportMissingTypeArguments="true"
/**
 * @template TKey of array-key
 * @template TValue
 */
final class Collection {}

function a(Collection $c): void {} // MissingTypeArguments

/** @param Collection<int, string> $c */
function b(Collection $c): void {} // no issue

/** @param Collection<*, *> $c */
function c(Collection $c): void {} // no issue
```

## How to fix

Write the type arguments in the docblock, or `*` for each one that can be anything (see [star projection](../../annotating_code/templated_annotations.md#star-projection)). Templates with a [default](../../annotating_code/templated_annotations.md#template-defaults) can be left out.
