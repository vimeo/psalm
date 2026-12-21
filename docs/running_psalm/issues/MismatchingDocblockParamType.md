# MismatchingDocblockParamType

Emitted when an `@param` entry in a function’s docblock does not match the param typehint

```php
<?php

/**
 * @param int $b
 */
function foo(string $b) : void {}
```

A variadic parameter has string keys when arguments are passed by name, so a list doesn't match it:

```php
<?php

/**
 * @param list<string> $names
 */
function foo(string ...$names) : void {} // MismatchingDocblockParamType

/**
 * @param array<string> $names
 */
function bar(string ...$names) : void {} // no issue

/**
 * @no-named-arguments
 * @param list<string> $names
 */
function baz(string ...$names) : void {} // no issue
```
