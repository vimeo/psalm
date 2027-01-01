# Scalar types

## scalar

`int`, `bool`, `float`, `string` are examples of scalar types. Scalar types represent scalar values in PHP. These types are also valid types in PHP 7.
The type `scalar` is the supertype of all scalar types.

## int-range

Integer ranges indicate an integer within a range, specified using generic syntax: `int<x, y>`.  
`x` and `y` must be integer numbers.  
`x` can also be `min` to indicate PHP_INT_MIN, and `y` can be `max` to indicate PHP_INT_MAX. `PHP_INT_MIN` and `PHP_INT_MAX` work as bounds too, with or without a leading backslash. Other constants do not.

Examples:

* `int<-1, 3>`
* `int<min, 0>`
* `int<1, max>` (equivalent to `positive-int`)
* `int<0, max>` (equivalent to `non-negative-int`)
* `int<min, -1>` (equivalent to `negative-int`)
* `int<min, 0>` (equivalent to `non-positive-int`)
* `int<min, max>` (equivalent to `int`)
* `int<PHP_INT_MIN, PHP_INT_MAX>` (equivalent to `int`)
* `int<0, PHP_INT_MAX>` (equivalent to `non-negative-int`)

A union of ranges and integer literals keeps the gaps between them, and merges the ranges that overlap or touch.
Past 8 ranges and literals, Psalm closes the smallest gaps. A union of literals alone is not limited this way:

* `int<0, 5>|int<10, 20>` (6 to 9 excluded)
* `-1|positive-int` (0 excluded)
* `int<0, 4>|int<5, 9>` (same as `int<0, 9>`)
* `int<0, 4>|5` (same as `int<0, 5>`)
* `0|10|20|30|40|50|60|70|80|int<100, 200>` (same as `0|10|20|30|40|50|int<60, 80>|int<100, 200>`)

## int-mask&lt;1, 2, 4&gt;

Represents the type that is the result of a bitmask combination of its parameters.  
`int-mask<1, 2, 4>` corresponds to `0|1|2|3|4|5|6|7`.  

## int-mask-of&lt;MyClass::CLASS_CONSTANT_*&gt;

Represents the type that is the result of a bitmask combination of its parameters.  
This is the same concept as [`int-mask`](#int-mask1-2-4) but this type is used with a reference to constants in code: `int-mask-of<MyClass::CLASS_CONSTANT_*>` will correspond to `0|1|2|3|4|5|6|7` if there are three constants called `CLASS_CONSTANT_{A,B,C}` with values 1, 2 and 4.  

### Comparing masks

A value of an `int-mask` or `int-mask-of` type is a set of bits, and Psalm remembers it through `&`, `|` and `^`: `$mask & B` is a narrowed mask of the bits of `B`. A mask may only be compared by value with `0` (no bit set) or with all of its bits: any other comparison only matches one exact set of bits, where testing some bits with `($mask & B) === B` or `($mask & B) !== 0` is usually meant, and is reported as [IntMaskComparison](../../running_psalm/issues/IntMaskComparison.md).  

## array-key

`array-key` is the supertype (but not a union) of `int` and `string`.

## numeric

`numeric` is a supertype of `int` or `float` or [`numeric-string`](#numeric-string).

## number, callback

Old docblocks use `number` for `int|float` and `callback` for `callable`. Psalm accepts these names, in any case, if no class, interface, enum, template or type alias has the name there. Write `int|float` and `callable` in new code.

```php
<?php
/**
 * @param number $n         int|float
 * @param callback|null $c  callable|null
 */
function run($n, $c): void {}

run(1.5, 'strlen'); // no issue
run('a', null);     // InvalidArgument
```

```php
<?php
namespace App;

final class Number {}

/** @param Number $n */
function show($n): void {}

show(new Number()); // no issue
show(1);            // InvalidArgument
```

In a native type, `number` and `callback` are always class names. `callback` takes no signature: write `callable(int): string`.

## class-string, interface-string

Psalm supports a special meta-type for `MyClass::class` constants, `class-string`, which can be used everywhere `string` can.

For example, given a function with a `string` parameter `$class_name`, you can use the annotation `@param class-string $class_name` to tell Psalm make sure that the function is always called with a `::class` constant in that position:

```php
<?php
class A {}

/**
 * @param class-string $s
 */
function takesClassName(string $s) : void {}
```

`takesClassName("A");` would trigger a `TypeCoercion` issue, whereas `takesClassName(A::class)` is fine.

You can also parameterize `class-string` with an object name e.g. [`class-string<Foo>`](value_types.md#regular-class-constants). This tells Psalm that any matching type must either be a class string of `Foo` or one of its descendants.

`interface-string<Foo>` is the name of `Foo` or of an interface that extends it:

```php
<?php
interface Payable {}
interface Refundable extends Payable {}
final class Invoice implements Payable {}

/** @param interface-string<Payable> $name */
function takes(string $name): void {}

takes(Refundable::class); // no issue
takes(Invoice::class);    // InvalidArgument
```

## trait-string

Psalm also supports a `trait-string` annotation denoting a trait that exists.

## enum-string

Psalm also supports a `enum-string` annotation denote an enum that exists.

## callable-string

`callable-string` denotes a string value that has passed an `is_callable` check.

## numeric-string

`numeric-string` denotes a string value that has passed an `is_numeric` check.

## decimal-int-string, non-decimal-int-string

`decimal-int-string` denotes a string holding an integer in its canonical decimal form (`"0"`, `"123"`, `"-5"`, but not `"05"`, `"+5"`, `"-0"` or `"1.0"`). It is a `numeric-string`, and PHP casts it to an `int` when it is used as an array key: the keys of an `array<decimal-int-string, Foo>` are `int`s.

`non-decimal-int-string` denotes any other string, including `""`: it stays a string when it is used as an array key.

A `numeric-string` can be either, so it is cast to `int|numeric-string`:

```php
<?php
/**
 * @param decimal-int-string $d
 * @param non-decimal-int-string $s
 * @param numeric-string $n
 */
function f(string $d, string $s, string $n): void {
    $a = [$d => 1]; // non-empty-array<int, 1>
    $b = [$s => 1]; // non-empty-array<non-decimal-int-string, 1>
    $c = [$n => 1]; // non-empty-array<int|numeric-string, 1>
}
```

## literal-string

`literal-string` denotes a string value that is entirely composed of strings in your application.

Examples:

- `"hello " . "world"`
- `"hello " . Person::DEFAULT_NAME`
- `implode(', ', ["one", "two"])`
- `implode(', ', [1, 2, 3])`
- `"hello " . <another literal-string>`

Strings that don't pass this type check:

- `file_get_contents("foo.txt")`
- `$_GET["foo"]`
- `"hello " . $_GET["foo"]`

## literal-int

`literal-int` denotes an int value that is entirely composed of literal integers in your application.

Examples:

- `12`
- `12+42`

Integers that don't pass this type check:

- `(int) file_get_contents("foo.txt")`
- `(int) $_GET["foo"]`
- `((int)$_GET["foo"]) + 2`

## lowercase-string, non-empty-string, non-empty-lowercase-string

A non empty string, lowercased or both at once.

`lowercase-string` is what `strtolower()` leaves unchanged, and since PHP 8 that function only changes the ASCII letters. Uppercase letters outside of ASCII are not recognised:

```php
<?php
/** @return lowercase-string */
function ascii() { return 'Hello'; } // InvalidReturnStatement
/** @return lowercase-string */
function umlaut() { return 'Über'; } // no issue
```

`empty` here is defined as all strings except the empty string `''`. Another type `non-falsy-string` is effectively a subtype of `non-empty-string`, and also precludes the string value `'0'`.
