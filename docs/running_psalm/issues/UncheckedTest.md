# UncheckedTest

Emitted by [`psalm --test`](../command_line_usage.md#testing-what-psalm-reports) when Psalm couldn't check a part of the
tests. The run exits with `255`.

```php
<?php // fixtures/Example.php

use function Psalm\Testing\assertType;

function example(): int
{
    return 1;

    // UnevaluatedCode, and UncheckedTest: Psalm did not analyze this assertType() call
    assertType('int', 1);
}
```

It is also emitted when

- Psalm didn't analyze a file to its end, because it is in `<ignoreFiles>` or a parse error stopped the analysis;
- a file changed during the run;
- a link in `fixtures/` or `support/` leads to a directory with a file Psalm didn't analyze or couldn't read, or its target doesn't exist;
- there is no PHP file in `fixtures/`.

This issue can't be suppressed or expected by an `// error:` comment.
