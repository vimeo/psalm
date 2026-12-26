# UnusedClassConstant

Emitted when `--find-dead-code` is turned on and Psalm cannot find any uses of a private class constant.

```php
<?php // findUnusedCode="true"

final class Order
{
    private const STATUS_NEW = 'new';
    private const STATUS_PAID = 'paid'; // UnusedClassConstant

    public function status(): string
    {
        return self::STATUS_NEW;
    }
}

echo (new Order())->status();
```
