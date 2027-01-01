# UnhandledMatchCondition

Emitted when a match expression does not handle one or more options.

```php
<?php

function matchOne(): string {
    $foo = rand(0, 1) ? "foo" : "bar";

    return match ($foo) {
        'foo' => 'foo',
    };
}
```

A `null`, `true` or `false` that no arm handles is reported too:

```php
<?php

enum Suit { case Hearts; case Spades; }

function label(?Suit $suit): string {
    return match ($suit) { // UnhandledMatchCondition: null
        Suit::Hearts => 'hearts',
        Suit::Spades => 'spades',
    };
}

function isYes(?string $answer): bool {
    return match ($answer) { // no issue: other strings are left too
        'yes' => true,
        'no' => false,
    };
}
```

## Why this is bad

The above code will fail 50% of the time with an `UnhandledMatchError` error.
