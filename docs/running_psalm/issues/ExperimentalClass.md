# ExperimentalClass

Emitted when a class, interface, trait or enum marked `@experimental` is used, with [reportExperimentalUsage](https://psalm.dev/docs/running_psalm/configuration/#reportexperimentalusage) enabled

```php
<?php // reportExperimentalUsage="true"

/** @experimental */
final class Client {}

$client = new Client(); // ExperimentalClass
```
