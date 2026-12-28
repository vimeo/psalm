# UnreachableCatch

Emitted when an earlier `catch` of the same `try` already catches the class or a parent of it, so the later `catch` never runs

```php
<?php

function run(callable $work): string {
    try {
        $work();
        return 'ok';
    } catch (Exception $e) {
        return 'exception';
    } catch (RuntimeException $e) { // UnreachableCatch
        return 'runtime';
    }
}
```

Put the more specific `catch` first.
