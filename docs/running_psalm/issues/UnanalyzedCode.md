# UnanalyzedCode

Emitted when Psalm stops the analysis of a function, because what follows may depend on the value of a class that doesn't exist, or when it skips a class or the body of a function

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

A class isn't analyzed if its parent or an interface doesn't exist, even if the issue about it is suppressed. The body of a
function isn't analyzed if the native type of a parameter has a class that doesn't exist, but it is if only a docblock type
or the return type has one:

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

/** @param Missing $a */ // UndefinedDocblockClass
function qux(object $a): void { // $a is an object
    echo strlen([]); // InvalidArgument
}

/** @return list<Missing> */ // UndefinedDocblockClass
function baz(): array {
    echo strlen([]); // InvalidArgument
    return [];
}
```

## How to fix

Fix the issue reported just before, or the one suppressed on the class: the missing class often comes from a dependency that isn't installed, or that Psalm doesn't load.