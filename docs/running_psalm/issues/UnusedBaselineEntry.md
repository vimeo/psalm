# UnusedBaselineEntry

Emitted when a baseline entry is not being used to suppress an issue.

Enabled by [findUnusedBaselineEntry](../configuration.md#findunusedbaselineentry) 

A run of some files (`psalm src/Foo.php`) only reports the entries of those files, and leaves out the issues only a
run of the whole project reports: `ClassMustBeFinal`, `MissingImmutableAnnotation` and the unused code issues.

```php
<?php
$a = 'Hello, World!';
echo $a;
```
```xml
<?xml version="1.0" encoding="UTF-8"?>
<files>
    <file src="example.php">
        <UnusedVariable>
            <!-- The following entry is unused and should be removed. -->
            <code>$a</code>
        </UnusedVariable>
    </file>
</files>
```
