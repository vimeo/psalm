# ContinueTargetingSwitch

Emitted when a `continue` statement targets a `switch` rather than a loop.

```php
<?php

foreach ([1, 2, 3] as $i) {
    switch ($i) {
        case 2:
            continue;
    }

    echo $i;
}
```

## Why this is bad

In PHP, `switch` counts as a looping structure for `continue`, so a `continue` that targets a `switch` acts
like `break`: it only leaves the `switch`, and the code after the `switch` still runs. This is almost always
a mistake, and PHP 7.3 and above emit a compile-time warning for it.

## How to fix

To skip to the next iteration of the enclosing loop, add a level (`continue 2`). To leave the `switch`, use
`break`.
