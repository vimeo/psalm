# PossiblyUnusedClassConstant

Emitted when `--find-dead-code` is turned on and Psalm cannot find any uses of a public or protected class constant.
The public constants of a class marked [`@api`](../../annotating_code/supported_annotations.md#api-psalm-api) are not
reported.

```php
<?php // findUnusedCode="true"

final class Status
{
    public const OK = 200;
    public const TEAPOT = 418; // PossiblyUnusedClassConstant
}

echo Status::OK;
```

A fetch that may read any constant counts as a use of all of them:

```php
<?php // findUnusedCode="true"

final class Status
{
    public const OK = 200;
    public const TEAPOT = 418; // no issue
}

function code(string $name): mixed
{
    return constant(Status::class . '::' . $name);
}
```
