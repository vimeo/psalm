# ExperimentalFunction

Emitted when a function marked `@experimental` is called, with [reportExperimentalUsage](https://psalm.dev/docs/running_psalm/configuration/#reportexperimentalusage) enabled

```php
<?php // reportExperimentalUsage="true"

/** @experimental */
function trace(string $name): void {}

trace('checkout'); // ExperimentalFunction
```
