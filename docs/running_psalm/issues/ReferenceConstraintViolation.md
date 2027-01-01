# ReferenceConstraintViolation

Emitted when changing the type of a pass-by-reference variable

```php
<?php

function foo(string &$a) {
    $a = 5;
}
```

A variable passed by reference keeps the type of the parameter after the call only if the function keeps the reference:

```php
<?php

class A {
    private int $foo = 0;

    public function keep(int &$foo): void {
        $this->foo = &$foo;
    }
}

function increment(int &$foo): void {
    $foo++;
}

$a = 5;
increment($a);
$a = "a"; // no issue

$b = 5;
(new A())->keep($b);
$b = "b"; // ReferenceConstraintViolation
```
