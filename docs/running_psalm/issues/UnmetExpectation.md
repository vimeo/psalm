# UnmetExpectation

Emitted by [`psalm --verify`](../command_line_usage.md#testing-what-psalm-reports) when Psalm doesn't find what a
fixture expects. It can't be suppressed, and no `// error:` comment expects it.

```php
<?php // fixtures/Example.php

use function Psalm\Testing\assertType;

/** @param list<int> $ids */
function example(array $ids): void
{
    assertType('list<string>', $ids); // UnmetExpectation: assertType(): expected list<string>, actual list<int>

    // UnmetExpectation: Line 11 has no (other) error: InvalidArgument
    echo strlen('abc'); // error: InvalidArgument

    return;
    // UnevaluatedCode, and UnmetExpectation: assertType(): Psalm did not analyze this call
    assertType('list<int>', $ids);
}
```
