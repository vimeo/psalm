# LooseEqualityComparison

Emitted when code compares two values with `==`, `!=` or `<>`.

```php
<?php

function isAdmin(string $role): bool {
    return $role == 'admin'; // LooseEqualityComparison
}
```

## Why this is bad

`==` converts its operands before it compares them. `===` compares their types and values.

```php
<?php

var_dump('1e1' == '10');              // true, numeric strings compare as numbers
var_dump(0 == null);                  // true
var_dump('' == null);                 // true
var_dump('abc' == 0);                 // false, but true before PHP 8
var_dump([1, 2] == [1 => 2, 0 => 1]); // true, === also compares the order of the keys
```

## What isn't reported

Psalm doesn't report a `switch`.

`==` compares two objects of the same class by their properties, `===` checks whether both are the same object.
Psalm doesn't report it for the classes where that comparison is intended: `DateTimeInterface`, `DateTimeZone`, `GMP`
and `BcMath\Number`, subclasses and implementations included. Either object can be nullable.

```php
<?php

function f(DateTimeImmutable $a, ?DateTimeImmutable $b, int $i): void {
    if ($a == $b) {}    // no issue, compares the dates
    if ($b == null) {}  // LooseEqualityComparison
    if ($a == 'now') {} // LooseEqualityComparison
    switch ($i) {       // no issue
        case 1:
            break;
    }
}
```

List your own classes and interfaces in
[`<classesComparedByValue>`](../configuration.md#classescomparedbyvalue). For other objects the message says so:

```
== compares the properties of the objects: use ===, or list their class in <classesComparedByValue>
```

```xml
<classesComparedByValue>
  <class name="Money\Money" />
</classesComparedByValue>
```

```php
<?php

namespace Money;

final class Money {
    public function __construct(public int $amount, public string $currency) {}
}

function isSame(Money $a, ?Money $b): bool {
    return $a == $b; // no issue, but LooseEqualityComparison without the config above
}
```

## How to fix

Compare with `===` and `!==`. If the code relies on `==`, convert the operand yourself, or keep `==` and suppress the
issue with the reason.

```php
<?php

final class Point {
    public function __construct(public int $x, public int $y) {}
}

function isAdmin(string $role): bool {
    return $role === 'admin'; // no issue
}

function isOwner(int $userId, string $ownerId): bool {
    return $userId === (int) $ownerId; // no issue
}

function isSamePoint(Point $a, Point $b): bool {
    /** @psalm-suppress LooseEqualityComparison compares the coordinates */
    return $a == $b; // no issue
}
```

## Psalter

`vendor/bin/psalter --issues=LooseEqualityComparison` replaces `==` with `===`, and `!=` and `<>` with `!==`, if both
give the same result for every value of the compared types. It changes nothing else.

```php
<?php

final class Foo {}

/** @param list<int> $ids */
function check(int $i, bool $b, string $s, ?string $t, ?Foo $o, Foo $p, float $f, array $ids, mixed $m): void {
    if ($i == 0) {}     // becomes $i === 0
    if ($b != true) {}  // becomes $b !== true
    if ($s == 'abc') {} // becomes $s === 'abc'
    if ($s <> '') {}    // becomes $s !== ''
    if ($o == null) {}  // becomes $o === null
    if ($s == '10') {}  // stays, '1e1' == '10'
    if ($s == $t) {}    // stays, '1e1' == '10' and '' == null
    if ($i == $s) {}    // stays, 1 == '1'
    if ($i == null) {}  // stays, 0 == null
    if ($f == 1.0) {}   // stays, 1 == 1.0 and Psalm accepts an int for a float
    if ($o == $p) {}    // stays, two objects with equal properties are ==
    if ($ids == []) {}  // stays, Psalter replaces no comparison of arrays
    if ($m == 1) {}     // stays, mixed can be any value
}
```

If Psalm analyses code for PHP 7, a comparison with a `string` stays too, because `'abc' == 0` is true there.

Psalter treats the result of int arithmetic (`+`, `-`, `*`, `++`) as an int, but PHP gives a float if it overflows:
Psalter replaces `$i + 1 == $i` with `$i + 1 === $i`, which is false instead of true if `$i` is `PHP_INT_MAX`.

Psalter keeps a comparison if the type of an operand comes from a docblock, because `===` may change the result if the
docblock is wrong. It still trusts an `@param int` that narrows a native `int|string`. Use `--safe-types=false` to
replace the comparisons of docblock types too.

Reading an offset that an array doesn't have gives null, so Psalter counts an offset read in the comparison as possibly
null, unless the array shape has the key. With `--safe-types=false`:

```php
<?php

/**
 * @param array<string, int> $counts
 * @param array{id: int} $row
 */
function g(array $counts, array $row): void {
    if ($counts['a'] == 0) {}                        // stays, null == 0
    if ($row['id'] == 0) {}                          // becomes $row['id'] === 0
    if (isset($counts['b']) && $counts['b'] == 0) {} // becomes $counts['b'] === 0
    $count = $counts['c'];
    if ($count == 0) {}                              // becomes $count === 0, Psalm infers int for $count
}
```

Psalter can't tell that `$count` may be null, so fix the offsets Psalm reports first: `PossiblyUndefinedArrayOffset`,
and `PossiblyUndefinedStringArrayOffset` and `PossiblyUndefinedIntArrayOffset` if you turn on
[`ensureArrayStringOffsetsExist`](../configuration.md#ensurearraystringoffsetsexist) and
[`ensureArrayIntOffsetsExist`](../configuration.md#ensurearrayintoffsetsexist). Psalm reports none of them for a
destructuring with keys (`['c' => $count] = $counts;`), so check those yourself.

Psalter doesn't change a trait if you give it exactly one path, because a class that uses the trait may be outside
the path. Run it without a path to fix traits.

## In an existing project

Run Psalter first, then fix the comparisons it leaves, or report them as info until you do:

```xml
<issueHandlers>
  <LooseEqualityComparison errorLevel="info" />
</issueHandlers>
```
