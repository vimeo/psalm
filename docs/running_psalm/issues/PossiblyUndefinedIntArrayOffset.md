# PossiblyUndefinedIntArrayOffset

Emitted when the config flag `ensureArrayIntOffsetsExist` is set to `true` and an integer-keyed offset is not checked for existence

```php
<?php // ensureArrayIntOffsetsExist="true"

/**
 * @param array<int, string> $arr
 */
function foo(array $arr) : void {
    echo $arr[0];
}
```

The config flag `ensureNonLiteralArrayIntOffsetsExist` reports an offset whose value Psalm doesn't know:

```php
<?php // ensureNonLiteralArrayIntOffsetsExist="true"

/**
 * @param array<int, string> $arr
 */
function foo(array $arr, int $key) : void {
    echo $arr[$key];
}
```
