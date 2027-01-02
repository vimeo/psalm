# UndefinedPropertyAssignment

Emitted when assigning a property on an object that does not have that property defined

```php
<?php

class A {}
$a = new A();
$a->foo = "bar";
```

A class with `#[AllowDynamicProperties]` takes any property, unless `@psalm-seal-properties` or a `@property` tag lists them:

```php
#[AllowDynamicProperties]
class A {}
$a = new A();
$a->foo = "bar"; // no issue
```
