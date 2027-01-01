# UnusedThrowsDocblock

Enabled when the `checkForThrowsDocblock` configuration option is enabled.

Emitted when a function declares `@throws` for an exception that its body can't throw.

```php
<?php // checkForThrowsDocblock="true"

/** @throws RuntimeException */
function increment(int $a): int {
    return $a + 1;
}
```

It isn't emitted for a method that can be overridden, where the tag is a contract for the overriding methods, for an exception that `ignoreExceptions` lets callees leave out, nor when the body calls something whose exceptions Psalm doesn't know, such as a callable, a builtin function, or a function of a dependency without `@throws`.
