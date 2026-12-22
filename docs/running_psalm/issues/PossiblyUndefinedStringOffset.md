# PossiblyUndefinedStringOffset

Emitted when the config flag `ensureStringOffsetsExist` is set to `true` and an integer offset is read from a string that may be empty

```php
<?php // ensureStringOffsetsExist="true"

function isOption(string $arg): bool {
    return $arg[0] === '-';
}
```

## How to fix

Check that the string isn't empty, or use a function that accepts an empty string:

```php
<?php // ensureStringOffsetsExist="true"

function isOption(string $arg): bool {
    return $arg !== '' && $arg[0] === '-'; // no issue
}

function isOptionToo(string $arg): bool {
    return str_starts_with($arg, '-'); // no issue
}
```

Only an empty string is detected: the length of a string that isn't empty is not checked.

```php
<?php // ensureStringOffsetsExist="true"

/** @param non-empty-string $arg */
function hasValue(string $arg): bool {
    return $arg[2] === '='; // no issue, even if $arg may have fewer than 3 characters
}
```
