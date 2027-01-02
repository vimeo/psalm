# UnimplementedAbstractMethod

Emitted when a class extends another, but does not implement all of its abstract methods

```php
<?php

abstract class A {
    abstract public function foo() : void;
}
class B extends A {}
```

An abstract property that a class leaves out is reported for each of its abstract hooks:

```php
<?php

abstract class A {
    abstract public string $name { get; }
}
class B extends A {}
```
