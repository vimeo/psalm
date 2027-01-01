# Value types

Psalm also allows you to specify values in types.

## null

This is the `null` value, destroyer of worlds. Use it sparingly. Psalm supports you writing `?Foo` to mean `null|Foo`.

## true, false

Use of `true` and `false` is also PHPDoc-compatible

## "some_string", 4, 3.14

Psalm also allows you specify literal values in types, e.g. `@return "good"|"bad"`

Integers and floats are written as in PHP code:

```
+1                     // 1
1_000                  // 1000
0x1F                   // 31
-0b101                 // -5
0o17                   // 15
017                    // 15
.5                     // 0.5
1.e3                   // 1000.0
08                     // invalid
1__000                 // invalid
9223372036854775808    // float, outside the range of int
-9223372036854775808   // int
0x8000000000000000     // invalid, outside the range of int
```

## Regular class constants

Psalm allows you to include class constants in types, e.g. `@return Foo::GOOD|Foo::BAD`. You can also specify explicit class strings e.g. `Foo::class|Bar::class`

If you want to specify that a parameter should only take class strings that are, or extend, a given class, you can use the annotation `@param class-string<Foo> $foo_class`. If you only want the param to accept that exact class string, you can use the annotation `Foo::class`:

```php
<?php
class A {}
class AChild extends A {}
class B {}
class BChild extends B {}

/**
 * @param class-string<A>|class-string<B> $s
 */
function foo(string $s) : void {}

/**
 * @param A::class|B::class $s
 */
function bar(string $s) : void {}

foo(A::class); // works
foo(AChild::class); // works
foo(B::class); // works
foo(BChild::class); // works
bar(A::class); // works
bar(AChild::class); // fails
bar(B::class); // works
bar(BChild::class); // fails
```

## Global constants

A global constant, built-in or defined in your code, is the type of its value. If a class has the same name, the name is the class.

```php
<?php
const SORT_OLDEST = 1;
const SORT_NEWEST = 2;

/** @param SORT_OLDEST|SORT_NEWEST $order */
function sortPosts(int $order): void {}

sortPosts(SORT_NEWEST); // no issue
sortPosts(3); // InvalidArgument
```

## Constant wildcards

`Foo::BAR_*` stands for the values of all the constants of `Foo` whose name starts with `BAR_`, and `Foo::*_BAR` for those whose name ends with `_BAR`. The `*` may stand anywhere in the name. `PHP_URL_*` stands for the values of all the global constants whose name starts with `PHP_URL_`, built-in or defined in your code, e.g. `@param PHP_URL_* $component` accepts `PHP_URL_SCHEME`, `PHP_URL_HOST` and the other `PHP_URL_*` constants, and `*_SOME` for those whose name ends with `_SOME`. In a namespace, an unqualified wildcard matches the constants of the namespace, or the global ones if none of the namespace match. A wildcard never matches the constants of a subnamespace.

```php
<?php
namespace App {
    const SORT_SOME = 1;
}

namespace {
    const READ_SOME = 2;
    const WRITE_SOME = 3;

    /** @param *_SOME $mode */
    function open(int $mode): void {}

    open(WRITE_SOME); // no issue
    open(App\SORT_SOME); // InvalidArgument
}
```
