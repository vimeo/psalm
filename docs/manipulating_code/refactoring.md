# Refactoring Code

Sometimes you want to make big changes to your codebase like moving methods or classes.

Psalm has a refactoring tool you can access with either `vendor/bin/psalm-refactor` or `vendor/bin/psalm --refactor`, followed by appropriate commands.

Only the files of the project change: a class of a dependency can't be moved or renamed. Interfaces and enums are moved and renamed as classes are, but a trait can't be.

`--dry-run` prints the diff of the changes and writes nothing:

```
vendor/bin/psalm-refactor --rename "Ns1\Foo::bar" --to "Ns1\Foo::baz" --dry-run
```

The code is read for the PHP version of the project, as `psalm` reads it: `phpVersion` in `psalm.xml`, else `require.php` in `composer.json`. `--php-version` overrides both:

```
vendor/bin/psalm-refactor --move "Ns1\Foo::bar" --into "Ns2\Baz" --php-version=7.4
```

## Moving all classes from one namespace to another

```
vendor/bin/psalm-refactor --move "Ns1\*" --into "Some\Other\Namespace"
```

This moves all classes in `Ns1` (e.g. `Ns1\Foo`, `Ns1\Baz`) into the specified namespace. Files are moved as necessary.

## Moving classes between namespaces

```
vendor/bin/psalm-refactor --move "Ns1\Foo" --into "Ns2"
```

This tells Psalm to move class `Ns1\Foo` into the namespace `Ns2`, so any reference to `Ns1\Foo` becomes `Ns2\Foo`). Files are moved as necessary.

A class moves by changing the `namespace` of its file, so everything declared next to it would move too. Psalm refuses the move if that is a class, an interface, a trait, an enum, a function or a constant that you don't move to the same namespace. This also applies to a file without a `namespace` statement. Declare it in another file first.

```php
<?php
namespace Ns1;

class Near {}
class Foo {}
```

```
Cannot rename Ns1\Foo into Ns2\Foo: Ns1\Near is declared next to it and would move too
```

## Moving and renaming classes

```
vendor/bin/psalm-refactor --rename "Ns1\Foo" --to "Ns2\Bar\Baz"
```

This tells Psalm to move class `Ns1\Foo` into the namespace `Ns2\Bar` and rename it to `Baz`, so any reference to `Ns1\Foo` becomes `Ns2\Bar\Baz`). Files are moved as necessary.

## Moving methods between classes

```
vendor/bin/psalm-refactor --move "Ns1\Foo::bar" --into "Ns2\Baz"
```

This tells Psalm to move a method named `bar` inside `Ns1\Foo` into the class `Ns2\Baz`, so any reference to `Ns1\Foo::bar` becomes `Ns2\Baz::bar`). Psalm currently allows you to move static methods between arbitrary classes, and instance methods into child classes of that instance.

## Moving and renaming methods

```
vendor/bin/psalm-refactor --rename "Ns1\Foo::bar" --to "Ns2\Baz::bat"
```

This tells Psalm to move method `Ns1\Foo::bar` into the class `Ns2\Baz` and rename it to `bat`, so any reference to `Ns1\Foo::bar` becomes `Ns2\Baz::bat`).

## Renaming methods

```
vendor/bin/psalm-refactor --rename "Ns1\Foo::bar" --to "Ns1\Foo::bat"
```

This also renames the methods that `Ns1\Foo::bar` overrides or implements, and those that override or implement them:

```php
<?php
interface Fooable { public function bar(): void; }                                    // renamed
class Foo implements Fooable { public function bar(): void {} }                       // renamed
class Child extends Foo { public function bar(): void {} }                            // renamed

class Items implements Countable { public function count(): int { return 0; } }       // refused: Countable isn't yours
```

## Renaming properties and constants

```
vendor/bin/psalm-refactor --rename 'Ns1\Foo::$bar' --to 'Ns1\Foo::$baz'
vendor/bin/psalm-refactor --rename 'Ns1\Foo::BAR' --to 'Ns1\Foo::BAZ'
```

As for methods, the declarations that override the property or the constant, and those it overrides, are renamed too:

```php
<?php
class Foo { public int $bar = 1; const BAR = 1; }                                     // renamed
class Child extends Foo { public int $bar = 2; const BAR = 2; }                       // renamed

class Failure extends Exception { protected $message = 'failed'; }                    // refused: Exception isn't yours
```
