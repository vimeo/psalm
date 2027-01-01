# MixedArrayAssignment

Emitted when trying to assign a value to an array offset on a value whose type Psalm cannot determine

```php
<?php

function setFirst(mixed $value): void {
    $value[0] = "5"; // MixedArrayAssignment
}
```
