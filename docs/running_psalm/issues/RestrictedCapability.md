# RestrictedCapability

Emitted when the code of a file that [`<capabilityRestrictions>`](../configuration.md#capabilityrestrictions) restricts
uses a capability its restriction forbids: in a statement, by calling code that uses it, or by declaring it. With
`<restriction capabilities="!write-globals">` over the file:

```php
<?php

final class Counter
{
    private static int $count = 0;

    public function next(): int
    {
        return ++self::$count; // RestrictedCapability
    }
}
```

## Why this is bad

The project chose to keep this code free of the capability. Global state written while one request is handled, for
example, is still there when a long-lived worker handles the next one.

## How to fix

Keep the state in an object the code is given:

```php
<?php

final class Counter
{
    private int $count = 0;

    public function next(): int
    {
        return ++$this->count; // no issue
    }
}
```

A memoizer whose writes don't change what the code computes can declare
[`write-caches`](../../annotating_code/purity_model.md#caches), which `!write-globals` allows. For a call, the message
names the path to the code that uses the capability: fix it there, or restrict its directory too, so that the use is
reported once, where it is (see [Restricting directories](../../annotating_code/purity_model.md#restricting-directories)).

A restriction doesn't find writes through objects that callees return, local aliases of global state or objects of
global state given to callees without an annotation, statements outside functions, or unannotated code Psalm doesn't
analyse. Declarations count as written: builtins like `mt_rand()` and the log methods of psr/log and monolog need
`write-globals`, and creating a closure or a first-class callable counts as running it (see
[What a restriction doesn't find](../../annotating_code/purity_model.md#what-a-restriction-doesnt-find)).
