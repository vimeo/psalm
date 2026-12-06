# UndefinedConstant

Emitted when referencing a constant that does not exist

```php
<?php

echo FOO_BAR;
```

Top-level code that needs a constant before its `const` declaration further down the file is reported too, also when it needs it through a class constant or a property default that PHP evaluates then:

```php
<?php

class B {
    const C = A;
}

echo A; // UndefinedConstant
new B; // UndefinedConstant

const A = 5;

echo A; // no issue
new B; // no issue
```

Only the initializers of the class itself are followed, not those of its parents, interfaces or traits. A constant that also exists outside the file (a native one, or one that a stub or another file declares) is not reported, and neither is any constant when [hoistConstants](../configuration.md#hoistconstants) is `true`.

Is also emitted for a constant of an extension Psalm has no stub for, when the PHP running Psalm doesn't load the extension.  
A native constant newer than the analysed PHP version is also reported, unless a check guards it or the code defines it:

```php
<?php // phpVersion="8.1"

echo PHP_BUILD_DATE; // UndefinedConstant: introduced in PHP 8.5
echo PHP_VERSION_ID >= 80500 ? PHP_BUILD_DATE : ''; // no issue
if (defined('PHP_BUILD_DATE')) {
    echo PHP_BUILD_DATE; // no issue
}
```
