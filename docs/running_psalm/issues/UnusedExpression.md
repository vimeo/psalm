# UnusedExpression

Emitted when `--find-dead-code` is turned on and a statement is an expression that has no effect, so that its result is lost

```php
<?php // findUnusedCode="true"

function check(int $a, int $b): bool {
    $a === $b; // UnusedExpression
    return $a > $b;
}
```

It isn't emitted when the expression may call code: a call, an assignment, or an operator that may convert an object by
one of its magic methods, as `$object . ''` may call `__toString()`.
