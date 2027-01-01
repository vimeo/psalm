# PossiblyInvalidReturnType

Emitted when each value a function returns may match its return type, but some may not (emitted with
`PossiblyInvalidReturnStatement`)

```php
<?php

function foo(int|string $a) : int {
    return $a;
}
```

If one of the `return` statements never matches, the issue is an [InvalidReturnType](InvalidReturnType.md).
