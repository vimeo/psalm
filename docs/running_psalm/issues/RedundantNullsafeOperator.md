# RedundantNullsafeOperator

This is a codestyle rule, it does not indicate a possible bug.

Emitted when a `?->` property fetch is inside `isset()`, `empty()` or the left side of `??`: these already give `null` when the object is `null`.

```php
<?php

final class Foo {
    public string $bar = '';
}

function test(?Foo $foo): void {
    if (isset($foo?->bar)) {
        echo "Property exists";
    }

    echo $foo?->bar ?? 'default';
}
```

To fix, use `->`:

```php
<?php

final class Foo {
    public string $bar = '';
}

function test(?Foo $foo): void {
    if (isset($foo->bar)) {
        echo "Property exists";
    }

    echo $foo->bar ?? 'default';
}
```

Method calls are not reported: `isset($foo?->baz()->bar)` and `$foo?->baz() ?? 'default'` need the `?->`, as calling a method on `null` throws an error.

Nor is a chain whose offset or property name has side effects, because `?->` skips them for a `null` object:
`$foo?->items[$i++] ?? 0` doesn't change `$i`, `$foo->items[$i++] ?? 0` does.

When the object can never be `null`, Psalm reports [RedundantCondition](RedundantCondition.md) and [TypeDoesNotContainNull](TypeDoesNotContainNull.md) instead.
