# UnusedConstructor

Emitted when `--find-dead-code` is turned on and Psalm cannot find any uses of a given private constructor or function.
A private constructor without parameters and with an empty body is not reported: it is there to forbid `new`.

```php
<?php // findUnusedCode="true"

class A {
    private function __construct() {
        echo "created";
    }

    public static function createInstance() : void {}
}
A::createInstance();
```
