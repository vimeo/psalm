# ExperimentalMethod

Emitted when a method marked `@experimental` is called or overridden, with [reportExperimentalUsage](https://psalm.dev/docs/running_psalm/configuration/#reportexperimentalusage) enabled

```php
<?php // reportExperimentalUsage="true"

interface Stream {
    /** @experimental */
    public function open(): void;
}

final class Client implements Stream {
    /** @experimental */
    public function stream(): void {}

    public function open(): void {} // no issue: an interface or abstract method has to be implemented
}

(new Client())->stream(); // ExperimentalMethod
```
