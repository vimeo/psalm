# ParseError

Emitted when the PHP Parser encounters an error.

```php
<?php

class A {
  public function foo() : void {
    echo "foo"
  }
}
```

Syntax that the analysed PHP version does not support is reported too:

```php
<?php // phpVersion="8.2"

final class A {
  public const int X = 1; // ParseError: typed class constants need PHP 8.3
  public const Y = 1; // no issue
}
```
