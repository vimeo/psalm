# UnanalyzedCode

Emitted when Psalm stops the analysis of a function, because what follows may depend on the value of a class that doesn't exist

```php
<?php

function foo(): void {
    $a = Missing::create(); // UndefinedClass
    $a->run(); // UnanalyzedCode: from here on, Psalm reports nothing in the function
    echo strlen([]); // not analyzed
}
```

`$this` in a function that isn't in a class, and `parent` in a class without a parent, stop the analysis too:

```php
<?php

function foo(): void {
    $this->run(); // InvalidScope
    echo strlen([]); // UnanalyzedCode
}
```

When no statement follows, the rest of the statement is reported:

```php
<?php

function foo(string $a): string {
    return Missing::create() . $a; // UndefinedClass, then UnanalyzedCode on $a
}
```

A class whose parent, interface or trait doesn't exist isn't analyzed, even if the issue about it is suppressed, nor is a
function with a class that doesn't exist in its signature:

```php
<?php

/** @psalm-suppress UndefinedClass */
class A extends Missing {
    public function foo(): void { // UnanalyzedCode
        echo strlen([]); // not analyzed
    }
}

function bar(Missing $a): void { // UndefinedClass
    echo strlen([]); // UnanalyzedCode
}
```

## How to fix

Fix the issue reported just before: the class often comes from a dependency that isn't installed, or that Psalm doesn't load.