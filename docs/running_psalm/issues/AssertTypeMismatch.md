# AssertTypeMismatch

Emitted by [`psalm --test`](../command_line_usage.md#testing-what-psalm-reports) when the value given to `assertType()`
doesn't have exactly the expected type.

```php
<?php // fixtures/Example.php

use function Psalm\Testing\assertType;

$one = 1;
assertType('1', $one);   // no issue
assertType('int', $one); // AssertTypeMismatch: Expected int, actual 1
assertType('?', $one);   // AssertTypeMismatch: "?" is not a type (Unexpected token ?), actual 1
```

It is also emitted when

- the expected type isn't a literal string, or Psalm infers no type for the value;
- Psalm analyzes the call several times and sees different types, such as in a trait two classes use.

This issue can't be suppressed or expected by an `// error:` comment.
