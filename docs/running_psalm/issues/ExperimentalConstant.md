# ExperimentalConstant

Emitted when a class constant or enum case marked `@experimental` is used, with [reportExperimentalUsage](https://psalm.dev/docs/running_psalm/configuration/#reportexperimentalusage) enabled

```php
<?php // reportExperimentalUsage="true"

final class Limits {
    /** @experimental */
    public const BATCH_SIZE = 100;
}

echo Limits::BATCH_SIZE; // ExperimentalConstant
```
