# ParentNotFound

Emitted when using `parent::` in a class without a parent class, or when calling a method on a value that a docblock
types as `parent` of such a class.

```php
<?php

class A {
  public function foo() : void {
    parent::foo();
  }
}
```
