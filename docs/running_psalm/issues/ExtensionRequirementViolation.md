# ExtensionRequirementViolation

Emitted when a class using a trait, or implementing an interface, does not extend the class its `@psalm-require-extends` names.

```php
<?php

class A { }

/**
 * @psalm-require-extends A
 */
trait T { }

/**
 * @psalm-require-extends A
 */
interface I { }

class B {
    use T; // ExtensionRequirementViolation
}

class C implements I { } // ExtensionRequirementViolation

class D extends A implements I { } // no issue
```
