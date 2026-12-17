# MissingStrictParameter

Emitted when `in_array()`, `array_search()` or `array_keys()` with a search value is called without its `$strict`
argument.

```php
<?php

/** @param list<string> $codes */
function isKnown(string $code, array $codes): bool {
    return in_array($code, $codes); // MissingStrictParameter
}
```

## Why this is bad

Without `$strict`, these functions compare with `==`, and `==` converts values before it compares them.

```php
<?php

in_array('1e1', ['10']);                    // true, numeric strings compare as numbers
in_array('1e1', ['10'], true);              // false

array_search('1e1', ['10']);                // 0
array_search('1e1', ['10'], true);          // false

array_keys(['10', '1e1', 'x'], '10');       // [0, 1]
array_keys(['10', '1e1', 'x'], '10', true); // [0]

in_array('abc', [0]);                       // false, but true before PHP 8
```

## How to fix

Pass `true` to compare with `===`. Pass `false` to state that you want the comparison with `==`.

```php
<?php

in_array($code, $codes);                                 // MissingStrictParameter
in_array($code, $codes, true);                           // no issue, compares with ===
in_array($code, $codes, false);                          // no issue, compares with ==
in_array($code, $codes, strict: true);                   // no issue
in_array(strict: true, haystack: $codes, needle: $code); // no issue

array_search($code, $codes);                             // MissingStrictParameter
array_search($code, $codes, true);                       // no issue
```

`array_keys()` compares values only when it gets a search value.

```php
<?php

array_keys($codes);              // no issue, nothing is compared
array_keys($codes, $code);       // MissingStrictParameter
array_keys($codes, $code, true); // no issue
```

Psalm also reports calls made through `call_user_func()`, `call_user_func_array()` and a closure.

```php
<?php

call_user_func('in_array', $code, $codes);         // MissingStrictParameter
call_user_func_array('in_array', [$code, $codes]); // MissingStrictParameter

$contains = in_array(...);
$contains($code, $codes);                          // MissingStrictParameter
```
