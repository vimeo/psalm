# InvalidAttribute

Emitted when using an attribute on an element that doesn't match the attribute's target

```php
<?php
namespace Foo;

#[\Attribute(\Attribute::TARGET_CLASS)]
class Table {
    public function __construct(public string $name) {}
}

#[Table("videos")]
function foo() : void {}
```

`#[\ReturnTypeWillChange]` only silences the tentative return type of a native method. On an override of another method,
delete the attribute and declare the return type:

```php
<?php

class A {
    public function run(): int { return 0; }
}

final class B extends A {
    #[\Override]
    #[\ReturnTypeWillChange] // InvalidAttribute: A::run() is not native
    public function run(): int { return 1; }
}

final class Items implements Countable {
    #[\Override]
    #[\ReturnTypeWillChange] // no issue: Countable::count() has a tentative return type
    public function count() { return 1; }
}
```
