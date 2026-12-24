# DuplicateArrayKey

Emitted when an array has a key more than once

```php
<?php

$arr = [
    'a' => 'one',
    'b' => 'two',
    'c' => 'this text will be overwritten by the next line',
    'c' => 'three',
];
```

This can be caused by variadic arguments if `@no-named-arguments` is not specified:

```php
<?php
function foo($bar, ...$baz): array
{
    return [$bar, ...$baz]; // $baz is array<array-key, mixed> since it can have named arguments
}
```

Psalm does not report an item that overrides a string key of an array unpacked before it. It still reports an integer key, since unpacking renumbers integer keys:

```php
<?php

$defaults = ['timeout' => 30, 'retries' => 3];
$list = ['a', 'b'];

$options = [...$defaults, 'timeout' => 300]; // no issue
$options = ['timeout' => 10, ...$defaults, 'timeout' => 300]; // DuplicateArrayKey
$letters = [...$list, 0 => 'c']; // DuplicateArrayKey
```

## How to fix

Remove the offending duplicates:

```php
<?php

$arr = [
    'a' => 'one',
    'b' => 'two',
    'c' => 'three',
];
```

The first matching `'c'` key was removed to prevent a change in behaviour (any new duplicate keys overwrite the values of previous ones).
