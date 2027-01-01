# AbstractMethodCall

Emitted when an abstract method is called directly

```php
<?php

abstract class Base {
    abstract public static function bar(): void;

    public static function viaSelf(): void {
        self::bar(); // AbstractMethodCall
    }

    public static function viaStatic(): void {
        static::bar(); // no issue: runs the method of the subclass
    }
}

Base::bar(); // AbstractMethodCall
```

## Why this is bad

It's not allowed by PHP.
