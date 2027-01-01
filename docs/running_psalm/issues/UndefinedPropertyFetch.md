# UndefinedPropertyFetch

Emitted when getting a property on an object that does not have that property defined

```php
<?php

class A {}
$a = new A();
echo $a->foo;
```

A class with `#[AllowDynamicProperties]` takes any property, unless `@psalm-seal-properties` or a `@property` tag lists them:

```php
#[AllowDynamicProperties]
class A {}
$a = new A();
echo (string) $a->foo; // no issue, $a->foo is mixed
```
