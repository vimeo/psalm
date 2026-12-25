# UnsupportedReferenceUsage

Emitted when Psalm encounters a reference that it is not currently able to track (for instance a reference to an array
offset whose key is the result of a call: `$foo = &$bar[strrev($baz)]`). When an unsupported reference is encountered,
Psalm will issue this warning and treat the variable as though it wasn't actually a reference.

Assigning a function or method result returned by reference to a local variable (for example,
`$value = &getReference()`) is supported. Psalm treats writes through that variable as potentially affecting external state, even when it cannot
identify the returned reference's precise target. More complex reference targets may still trigger this diagnostic.

## How to fix

This can sometimes be fixed by using a temporary variable:

```php
<?php

/** @var array<string, int> */
$bar = [];
$baz = (string) getenv('KEY');

$foo = &$bar[strrev($baz)];
```

can be turned into

```php
<?php

/** @var array<string, int> */
$bar = [];
$baz = (string) getenv('KEY');

$offset = strrev($baz);
$foo = &$bar[$offset];
```
