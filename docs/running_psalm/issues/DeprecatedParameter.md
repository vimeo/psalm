# DeprecatedParameter

Emitted when passing an argument to a parameter whose own docblock has `@deprecated`:

```php
<?php

function connect(
    string $host,
    /** @deprecated */
    int $timeout = 30,
    bool $secure = true,
): void {}

connect('localhost'); // no issue
connect('localhost', secure: false); // no issue
connect('localhost', 10); // DeprecatedParameter
connect('localhost', timeout: 10); // DeprecatedParameter
```

A required parameter is reported too, even though the call can't leave it out yet:

```php
<?php

function connect(
    /** @deprecated */
    string $driver,
    string $host,
): void {}

connect('tcp', 'localhost'); // DeprecatedParameter
```

`@deprecated` on a promoted parameter deprecates its property, not the parameter:

```php
<?php

final class Connection {
    public function __construct(
        /** @deprecated */
        public int $timeout = 30,
    ) {}
}

$connection = new Connection(10); // no issue
echo $connection->timeout; // DeprecatedProperty
```

## Why this is bad

The `@deprecated` tag is normally indicative of code that will stop working in the near future.

## How to fix

Don’t pass the deprecated parameter. Name the arguments after it if there are any.

If the parameter is required, give it a default value first, so that calls can leave it out.
