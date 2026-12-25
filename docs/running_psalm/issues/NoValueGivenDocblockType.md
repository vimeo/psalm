# NoValueGivenDocblockType

Emitted when conditions leave no possible type for a value, but only because of the types given in docblocks.

PHP does not check docblocks, so the code can still run (e.g. when it checks user input). This is distinct from [NoValue](NoValue.md), which applies to the types PHP guarantees.

```php
<?php

/** @param string $s */
function foo($s): void {
    if (!is_string($s)) {
        throw new InvalidArgumentException("Unexpected value $s"); // NoValueGivenDocblockType
    }
}
```

Suppressing `NoValue` also suppresses this issue.
