# UnimplementedInterfaceMethod

Emitted when a class `implements` an interface but does not implement all of its methods

```php
<?php

interface I {
    public function foo() : void;
}
class A implements I {}
```

A property of the interface is reported for each of its hooks:

```php
<?php

interface I {
    public string $name { get; }
}
class A implements I {}
```
