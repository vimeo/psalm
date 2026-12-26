# PossiblyUnusedEnumCase

Emitted when `--find-dead-code` is turned on and Psalm cannot find any uses of an enum case.

```php
<?php // findUnusedCode="true"

enum Suit
{
    case Hearts;
    case Spades; // PossiblyUnusedEnumCase
}

echo Suit::Hearts->name;
```

`cases()`, `from()` and `tryFrom()` use every case of the enum:

```php
<?php // findUnusedCode="true"

enum Suit: string
{
    case Hearts = 'H';
    case Spades = 'S'; // no issue
}

echo Suit::from('H')->name;
```
