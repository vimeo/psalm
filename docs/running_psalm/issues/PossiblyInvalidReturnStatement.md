# PossiblyInvalidReturnStatement

Emitted when some of the types a returned value may have do not match the return type

```php
<?php

function foo(int|string $a) : int {
    return $a; // emitted here
}
```

`null` and `false` do not count as a match: returning a `Foo|null` for a `?Bar` is an
[InvalidReturnStatement](InvalidReturnStatement.md).
