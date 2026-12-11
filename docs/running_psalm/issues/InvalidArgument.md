# InvalidArgument

Emitted when a supplied function/method argument is incompatible with the method signature or docblock one.

```php
<?php

class A {}

function foo(A $a) : void {}

/**
 * @param string $s
 */
function callFoo($s) : void {
    foo($s);
}
```

For an array shape, the lines after the message name the keys that do not fit:

```php
<?php

/** @param array{id: int, name: string} $user */
function save(array $user): void {}

save(['id' => '1']); // InvalidArgument
```

```
Argument 1 of save expects array{id: int, name: string}, but array{id: '1'} provided
  key 'name' is missing
  offset 'id' expects int, '1' provided
```

## Why it’s bad

Calling functions with incorrect values will cause a fatal error at runtime.

## How to fix

Sometimes this message can just be the result of an incorrect docblock.

You can fix by correcting the docblock, or converting to a function signature:

```php
<?php

class A {}

function foo(A $a) : void {}

function callFoo(A $a) : void {
    foo($a);
}
```
