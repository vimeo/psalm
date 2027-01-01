# InternalClass

Emitted when attempting to access a class marked as internal an unrelated namespace or class, or attempting
to access a class marked as psalm-internal to a different namespace.

```php
<?php

namespace A {
    /**
     * @internal
     */
    class Foo { }
}

namespace B {
    class Bat {
        public function batBat(): void {
            $a = new \A\Foo();
        }
    }
}
```

Extending or implementing an internal class or interface, and using an internal trait, are reported too:

```php
<?php

namespace A {
    /** @internal */
    interface I {}

    /** @internal */
    trait T {}
}

namespace B {
    class ImplementsIt implements \A\I {} // InternalClass

    interface ExtendsIt extends \A\I {} // InternalClass

    class UsesIt {
        use \A\T; // InternalClass
    }
}
```
