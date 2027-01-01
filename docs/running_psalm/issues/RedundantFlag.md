# RedundantFlag

Emitted when a flag is redundant. e.g. FILTER_NULL_ON_FAILURE won't do anything when the default option is specified and the value is a scalar

```php
<?php
function host(string $host): string {
    return filter_var($host, FILTER_VALIDATE_DOMAIN, ['options' => ['default' => 'world.com'], 'flags' => FILTER_NULL_ON_FAILURE]);
}
```
