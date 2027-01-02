# InvalidConstantArgument

Emitted when a builtin constant is given for a parameter of a builtin function or method that doesn't take it. Constants of your code and plain ints aren't checked.

```php
<?php

function decode(string $json): mixed {
    return json_decode($json, true, JSON_THROW_ON_ERROR); // InvalidConstantArgument: $depth, not $flags
}

echo json_encode([1], LOCK_EX); // InvalidConstantArgument: a flag of flock()
echo parse_url("https://psalm.dev", PHP_URL_HOST | PHP_URL_PORT); // InvalidConstantArgument: takes one
echo json_encode([1], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); // no issue
echo json_encode(json_decode("[]", true, 512, JSON_THROW_ON_ERROR)); // no issue
```
