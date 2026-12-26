# Callable types

Psalm supports a special format for `callable`s of the form. It can also be used for annotating `Closure`.

```
callable(Type1, OptionalType2=, SpreadType3...):ReturnType
```

Adding `=` after the type implies it is optional, and suffixing with `...` implies the use of the spread operator.

A parameter may have a name, `&` passes it by reference, and a parameter without a type is `mixed`:

```php
<?php
/**
 * @param callable(int&): void $inc        same as callable(int &$n): void
 * @param callable($key, &$value): void $f same as callable(mixed, mixed &$value): void
 */
function run(callable $inc, callable $f): void {
    $n = 1;
    $inc($n); // no issue
    $inc(1);  // InvalidPassByReference
}
```

`|` and `&` end the return type. Write parentheses to return a union or an intersection:

```php
/** @return callable(): ?A|B */   // (callable(): ?A)|B
/** @return callable(): A&B */    // (callable(): A)&B
/** @return callable(): A&B|C */  // ((callable(): A)&B)|C
/** @return callable(): (?A|B) */ // returns ?A|B
/** @return callable(): (A&B) */  // returns A&B
```

Using this annotation you can specify that a given function return a `Closure` e.g.

```php
<?php
/**
 * @return Closure(bool):int
 */
function delayedAdd(int $x, int $y) : Closure {
  return function(bool $debug) use ($x, $y) {
    if ($debug) echo "got here" . PHP_EOL;
    return $x + $y;
  };
}

$adder = delayedAdd(3, 4);
echo $adder(true);
```

`callable-object(...)` is an object that can be called with the given signature:

```php
<?php
/** @param callable-object(int): string $c */ // same as object&callable(int): string
function callWithOne(object $c): string {
    return $c(1);
}

/** @param callable-object<T>(T): T $c */ // same as object&callable<T>(T): T
function callIdentity(object $c): int {
    return $c(1);
}

/** @param (callable-object(int): string)&Countable $c */ // same as callable-object(int): string&Countable
function callCountable(object $c): string {
    return $c(count($c));
}
```

## Generic callables

A callable type can declare templates before its parameters. Each call infers them from its arguments:

```php
<?php
/**
 * @param Closure<T>(T): T $id
 * @param callable<T of int = 0>(T=): T $count
 */
function demo(Closure $id, callable $count): void {
    $id(1);      // 1
    $id("a");    // 'a'
    $count(5);   // 5
    $count();    // 0
    $count("a"); // InvalidArgument
}
```

`callable` takes the same forms as `Closure`, and `pure-Closure<T>(T): T` is `Closure[pure]<T>(T): T`.
`T as int` means `T of int`, as for `@template`. A template has no lower bound and no variance:
`callable<T super int>(T): T`, `callable<covariant T>(T): T` and `callable<invariant T>(T): T` are
`InvalidDocblock`.

A union of callables calls a generic one with its templates at their bounds. So do `array_filter()`,
`array_reduce()`, and `array_map()` unless it gets a single generic callback and one array:

```php
<?php
/**
 * @param Closure<T>(T): T|Closure(int): int $either
 * @param Closure<T>(T): T $id
 * @param Closure<A, B>(A, B): list{A, B} $pair
 */
function calls(Closure $either, Closure $id, Closure $pair): void {
    $either(1);                           // mixed
    array_map($id, [1, 2]);               // list{1|2, 1|2}
    array_map($pair, [1, 2], ["a", "b"]); // non-empty-list<list{mixed, mixed}>
}
```

### Assignability

Where a generic callable is expected, the argument must work for every type the templates allow:

```php
<?php
/** @param Closure<T>(T): T $f */
function takes(Closure $f): void {}

/** @param Closure(int): int $f */
function takesInt(Closure $f): void {}

/**
 * @param Closure<U>(U): U $any
 * @param Closure<U of int>(U): U $ints
 */
function forward(Closure $any, Closure $ints): void {
    takesInt($any);  // no issue
    takesInt($ints); // no issue
    takes($any);     // no issue
    takes($ints);    // InvalidArgument
}

takes(fn(int $x): int => $x); // InvalidArgument
takes(fn($x) => $x);          // no issue: Closure[pure]<T>(T):T
takes(fn($x) => 1);           // InvalidArgument

/**
 * @template T of int
 * @param T $x
 * @return T
 */
function intId(int $x): int { return $x; }

/** @param Closure<T of int>(T): T $f */
function takesBounded(Closure $f): void {}

takesBounded(intId(...)); // no issue: Closure[impure]<T of int>(T):T

/** @param Closure<T of int = 0>(): T $f */
function takesMaker(Closure $f): void {}

takesMaker(fn(): int => 0); // no issue: a call without arguments returns 0
takesMaker(fn(): int => 1); // InvalidArgument
```

A closure literal is generic if it declares `@template`, or if it has no docblock, its parameters declare no type,
default value or `...`, and it is given for a generic callable. A first-class callable of a templated function keeps
the function's templates, unless its signature computes a type from them (`key-of<T>`, a conditional type).

### Template names

A template of a callable type hides a template of the same name around it. It can't have the name of a type alias:

```php
<?php
/**
 * @template T
 * @param T $x
 * @param Closure<T>(T): T $f
 */
function hides(mixed $x, Closure $f): void {
    $f("a"); // 'a'
}

/** @param Closure<T>(T): Closure<U of T, T>(U, T): U $f */
function hidden(Closure $f): void {} // InvalidDocblock: a bound can't use the template its callable hides

/** @psalm-type Id = int */
final class Ids {
    /** @param Closure<Id>(Id): Id $f */
    public function alias(Closure $f): void {} // InvalidDocblock
}
```

### Limitations

These cases are not supported yet:

```php
<?php
/** @param Closure<A of B, B of int>(A): B $f */
function forward(Closure $f): void {} // UndefinedDocblockClass: a bound can't use a later template

/** @param Closure<T>(T): (T is int ? string : bool) $f */
function conditional(Closure $f): void {} // InvalidDocblock, as for T[K] and properties-of<T>

/** @param Closure<T, R>(callable(T): R): array{T, R} $f */
function higher(Closure $f): void {
    $f(fn(int $i): string => "x"); // list{mixed, 'x'}
}
```

A first-class callable of a method keeps the bounds of its templates.

## Pure callables

A callable type carries the capabilities (see [the purity model](../purity_model.md#capabilities))
the callable may use, given in square brackets after the keyword:

* `Closure[pure](int): int` / `callable[pure](int): int` - a pure callable, also written `pure-Closure(int): int` / `pure-callable(int): int`
* `Closure[write-props|io](): void` - any combination of capabilities
* `Closure[P](): void` - a purity template declared with `@psalm-purity-template`
* `Closure[_](): void` - in a parameter's type only, at any depth: the function inherits its purity from that parameter (see [purity templates](../purity_model.md#purity-templates))
* `Closure(): void` / `callable(): void` - an impure callable (the default), also written `impure-Closure(): void` / `impure-callable(): void`

The parameter list may be left out: `Closure[pure]` is any pure closure.

A callable needing fewer capabilities fits where more are allowed: a `pure-Closure` can be passed
for a `Closure[io]` parameter, but not the other way round. A closure's capabilities are inferred
from its body, so its type carries what it actually does.

This can be useful when the `callable` is used in a function with few capabilities (see [`@psalm-capabilities`](../supported_annotations.md#psalm-capabilities)), for example:

```php
<?php
/** @psalm-immutable */
class intList {
    /** @param list<int> $items */
    public function __construct(private array $items) {}
    
    /**
     * @param pure-callable(int, int): int $callback
     * @psalm-capabilities read-props
     */
    public function walk(callable $callback): int {
        return array_reduce($this->items, $callback, 0);
    }
}

$list = new intList([1,2,3]);

echo $list->walk(fn (int $c, int $v): int => $c + $v); // no issue: the closure is pure

echo $list->walk(fn (int $c, int $v): int => $c + random_int(1, $v)); // ArgumentTypeCoercion: the closure calls random_int(), which requires io
```
