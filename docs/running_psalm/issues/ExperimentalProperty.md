# ExperimentalProperty

Emitted when a property marked `@experimental` is used or overridden, with [reportExperimentalUsage](https://psalm.dev/docs/running_psalm/configuration/#reportexperimentalusage) enabled

```php
<?php // reportExperimentalUsage="true"

final class Client {
    /** @experimental */
    public int $timeout = 10;
}

echo (new Client())->timeout; // ExperimentalProperty
```
