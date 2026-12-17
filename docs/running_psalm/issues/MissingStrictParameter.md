# MissingStrictParameter

Emitted when `in_array()`, `array_search()` or `array_keys()` with a search value is called without its `$strict`
argument, so it compares with `==`.

```php
<?php

/** @param list<string> $codes */
function isKnown(string $code, array $codes): bool {
    return in_array($code, $codes); // MissingStrictParameter
}
```

## Why this is bad

`==` converts its operands before it compares them: `in_array('1e1', ['10'])` is `true`, and before PHP 8
`in_array('abc', [0])` was `true` too.

## How to fix

Pass `true` to compare with `===`, or `false` to keep the loose comparison:

```php
in_array($code, $codes, true);         // compares with ===, no issue
in_array($amount, $amounts, false);    // compares with ==, no issue
array_search($id, $ids, strict: true); // no issue
array_keys($items);                    // no issue: nothing is searched
```
