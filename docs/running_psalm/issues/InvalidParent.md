# InvalidParent

Emitted when a function return type or param type uses `parent`, but there's no parent class
```php
<?php

class Foo {
    public function f(): parent {}
}
```
