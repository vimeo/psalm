# PossiblyUnhandledMatchCondition

Emitted when a match expression without a default arm may get a value none of its arms handles, and Psalm can't name
every such value.

```php
<?php

function describe(int $code): string {
    return match ($code) { // PossiblyUnhandledMatchCondition
        200 => 'OK',
        404 => 'Not Found',
    };
}

function kind(Exception $e): string {
    return match (true) { // PossiblyUnhandledMatchCondition
        $e instanceof InvalidArgumentException => 'argument',
        $e instanceof RuntimeException => 'runtime',
    };
}
```

## Why this is bad

An unhandled value throws an `UnhandledMatchError`. Add a `default` arm, or narrow the type of the subject (`200|404`) so
Psalm can check that every value is handled.
