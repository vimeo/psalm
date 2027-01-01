# InvalidScope

Emitted when referring to `$this` outside a class

```php
<?php

echo $this;
```

Also emitted when `$this` is unset or bound to another value, which PHP refuses to compile

```php
<?php

final class A
{
    public function f(A $other): void
    {
        unset($this); // InvalidScope
        global $this; // InvalidScope
        static $this; // InvalidScope
        $this = &$other; // InvalidScope
        $this = $other; // InvalidScope
    }
}
```
