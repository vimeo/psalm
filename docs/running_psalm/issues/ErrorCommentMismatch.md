# ErrorCommentMismatch

Emitted by [`psalm --test`](../command_line_usage.md#testing-what-psalm-reports) when an `// error:` comment expects an
error that its line doesn't have, or when the comment is malformed, such as `// Error: X` or `/* error: X */`.

```php
<?php // fixtures/Example.php

echo strlen('abc'); // error: InvalidArgument
echo strlen([]);    // error: InvalidArgument, InvalidArgument
echo strlen([]);    // error: InvalidArgument "expects int"
echo strlen([]);    // error: Invalid argument
```

```
Line 3 has no (other) error: InvalidArgument
Line 4 has no (other) error: InvalidArgument
Line 5 has no (other) error: InvalidArgument "expects int"
Expected `error: IssueType "text"`, or a list of such items, on or before a line of code
```

Each item takes one error. Suppressed issues, info issues and a `ParseError` don't count.

This issue can't be suppressed or expected by an `// error:` comment.
