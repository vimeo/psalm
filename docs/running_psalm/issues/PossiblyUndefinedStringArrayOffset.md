# PossiblyUndefinedStringArrayOffset

Emitted when the config flag `ensureArrayStringOffsetsExist` is set to `true` and a string-keyed offset is not checked for existence

```php
<?php // ensureArrayStringOffsetsExist="true"

/**
 * @param array<string, string> $arr
 */
function foo(array $arr) : void {
    echo $arr["hello"];
}
```

The config flag `ensureNonLiteralArrayStringOffsetsExist` reports an offset whose value Psalm doesn't know:

```php
<?php // ensureNonLiteralArrayStringOffsetsExist="true"

/**
 * @param array<string, string> $arr
 */
function foo(array $arr, string $key) : void {
    echo $arr[$key];
}
```
