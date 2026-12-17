# LooseEqualityComparison

Emitted when code compares values with `==`, `!=` or `<>`.

```php
<?php

function isAdmin(string $role): bool {
    return $role == 'admin'; // LooseEqualityComparison
}
```

## Why this is bad

`==` converts its operands before it compares them, `===` compares their types and values.

```php
<?php

var_dump('1e1' == '10');              // true, numeric strings compare as numbers
var_dump(0 == null);                  // true
var_dump('abc' == 0);                 // false, but true before PHP 8
var_dump([1, 2] == [1 => 2, 0 => 1]); // true, === also compares the order of the keys
```

## How to fix

Compare with `===` and `!==`.

```php
<?php

function isAdmin(string $role): bool {
    return $role === 'admin'; // no issue
}
```

Psalm doesn't report a `switch`, and doesn't report `==` between two objects of classes that `==` compares by
value, where `===` checks whether both are the same object: `DateTimeInterface`, `DateTimeZone`, `GMP`,
`BcMath\Number`, the classes [`<valueComparedClasses>`](../configuration.md#valuecomparedclasses) lists, and their
subclasses and implementations.

```php
<?php

function f(DateTimeImmutable $a, ?DateTimeImmutable $b, int $i): void {
    if ($a == $b) {}    // no issue, compares the dates
    if ($a == null) {}  // LooseEqualityComparison
    if ($a == 'now') {} // LooseEqualityComparison
    switch ($i) {       // no issue
        case 1:
            break;
    }
}
```

## Psalter

`vendor/bin/psalter --issues=LooseEqualityComparison` replaces `==` with `===`, and `!=` and `<>` with `!==`, when
they give the same result for every value of the compared types. It leaves the rest of the code as it is.

Psalter trusts the types Psalm infers, docblock types included. An array offset read in the comparison itself counts
as possibly null unless the type of the array has that key, but a value read from an offset earlier (`[$a, $b] = $ints;`)
has the type Psalm gives it. Fix `PossiblyUndefinedArrayOffset` first (see
[`ensureArrayIntOffsetsExist`](../configuration.md#ensurearrayintoffsetsexist) and
[`ensureArrayStringOffsetsExist`](../configuration.md#ensurearraystringoffsetsexist) for keyed destructuring).

Psalter with exactly one path doesn't change the code of a trait: a class using it may be outside the path. Run it
without a path to fix traits.

```php
<?php

final class Foo {}

/** @param list<int> $ids */
function check(int $i, bool $b, string $s, ?Foo $o, float $f, array $ids): void {
    if ($i == 0) {}     // becomes $i === 0
    if ($b != true) {}  // becomes $b !== true
    if ($s == 'abc') {} // becomes $s === 'abc' if Psalm analyses PHP 8 or later
    if ($o == null) {}  // becomes $o === null
    if ($s <> '') {}    // becomes $s !== '' if Psalm analyses PHP 8 or later
    if ($s == '10') {}  // stays, '1e1' == '10'
    if ($i == $s) {}    // stays
    if ($f == 1.0) {}   // stays, Psalm accepts an int for a float
    if ($ids == []) {}  // stays
}
```
