# DynamicPropertyAssignment

Emitted when a property is assigned under a name that can be any string, so Psalm cannot check the value against the
type of the property.

```php
<?php

final class User {
    public int $id = 0;
    public string $name = "";
}

function set(User $user, string $property): void {
    $user->$property = "x"; // DynamicPropertyAssignment
}
```

## How to fix

Give the name a type that lists the properties:

```php
/** @param "id"|"name" $property */
function set(User $user, string $property, string $value): void {
    $user->$property = $value; // no issue
}

/** @param "id" $property */
function setId(User $user, string $property): void {
    $user->$property = "x"; // InvalidPropertyAssignmentValue
}
```

An object made to be written under any name is not reported: `stdClass`, a class with `__set()`, or a class with
`#[AllowDynamicProperties]`.
