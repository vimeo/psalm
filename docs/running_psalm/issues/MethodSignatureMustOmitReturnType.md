# MethodSignatureMustOmitReturnType

Emitted when `__construct()` or `__destruct()` declares any return type, or when `__clone()` declares a return type other than `void` (or `never` on PHP 8.1+, and none on PHP 7.4).

```php
<?php

class A {
    public function __construct(): void {}
}
```
