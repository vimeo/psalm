# InfiniteRecursion

Emitted when a function or method calls itself on every path through it, before it can return or throw, so it never returns

```php
<?php

final class A {
    public function name(): string {
        return $this->name();
    }
}
```

A call that only some paths reach is not reported:

```php
<?php

function depth(int $n): int {
    return $n === 0 ? 0 : depth($n - 1);
}
```

Neither is a call in every branch of an `if`/`else` or `?:`:

```php
<?php

function branches(int $n): int {
    if ($n > 0) {
        return branches($n - 1); // no issue
    } else {
        return branches($n + 1); // no issue
    }
}
```

A call in a `catch` is only reported when the `try` does nothing but throw an object that the `catch` takes:

```php
<?php

function retry(): void {
    try {
        throw new RuntimeException();
    } catch (RuntimeException $e) {
        retry(); // InfiniteRecursion
    }
}

function load(string $file): void {
    try {
        include $file;
    } catch (Error $e) {
        load($file); // no issue
    }
}
```

`$this->m()` and `static::m()` are reported even when a child class may override the method:

```php
<?php

class Node {
    public function depth(): int {
        return $this->depth(); // InfiniteRecursion
    }
}
```
