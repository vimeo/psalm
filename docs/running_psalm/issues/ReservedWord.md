# ReservedWord

Emitted when using a reserved word as a class name

```php
<?php

function foo(resource $res) : void {}
```

`instanceof iterable` is also reported, as no object is an instance of it:

```php
<?php

function foo(mixed $a): bool {
    return $a instanceof iterable; // ReservedWord
}
```

So is a class, an interface, a trait or an enum named like a type, if the analysed PHP version reserves that name:

```php
<?php

final class int {} // ReservedWord
interface iterable {} // ReservedWord: reserved since PHP 7.1
trait mixed {} // ReservedWord: reserved since PHP 8.0
enum never {} // ReservedWord: reserved since PHP 8.1
```

Names PHP deprecates are reported too, whatever PHP version you analyse:

```php
<?php

final class let {} // ReservedWord: let becomes a keyword in PHP 8.6
function readonly(): void {} // ReservedWord
const _ = 1; // ReservedWord
```

So is a template named like an existing class, on a class, an interface, a trait or a function, as it hides the class in their docblocks:

```php
<?php

final class Row {}

/**
 * @template Row
 */
interface Rows {} // ReservedWord
```
