# Callable types

Psalm supports a special format for `callable`s of the form. It can also be used for annotating `Closure`.

```
callable(Type1, OptionalType2=, SpreadType3...):ReturnType
```

Adding `=` after the type implies it is optional, and suffixing with `...` implies the use of the spread operator.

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

## Generic callables

A callable type can declare templates of its own in angle brackets before its parameters:

```
Closure<T>(T): T                   T is any type
Closure<T of int>(T): T            T is an int
Closure<T = int>(T=): T            T is int when no argument sets it
Closure<T of int = 0>(T=): T       a bound and a default
Closure<A, B>(A, B): list{A, B}    two templates
pure-Closure<T>(T): T              a pure closure, also written Closure[pure]<T>(T): T
callable<covariant T>(T): T        InvalidDocblock: a template of a callable type has no variance
```

`callable` takes the same forms as `Closure`. `T as int` and `T super int` mean `T of int`, as for `@template`.

### Calls

Each call infers the templates from its arguments, as a call of a
[templated function](../templated_annotations.md) does:

```php
<?php
/**
 * @param Closure<T>(T): T $id
 * @param callable<T of int = 0>(T=): T $count
 */
function demo(Closure $id, callable $count): void {
    $id(1);                 // 1
    $id("a");               // 'a'
    array_map($id, [1, 2]); // list{1|2, 1|2}
    $count(5);              // 5
    $count();               // 0
    $count("a");            // InvalidArgument
}
```

### Assignability

A generic callable fits where one of its instances is expected. Where a generic callable is expected, the
argument must work for every type the templates allow:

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
```

The names of the templates don't matter: `Closure<T>(T): T` and `Closure<U>(U): U` are the same type. Psalm
prints each template with the first of the names `T`, `T2`, and so on that nothing else in the type uses:

```
Closure<U>(U): U                       prints as Closure[impure]<T>(T):T
Closure<A>(A): Closure<B>(B): (A|B)    prints as Closure[impure]<T2>(T2):Closure[impure]<T>(T):(T|T2)
```

A closure literal that declares `@template` has a generic type:

```php
<?php
$id =
    /**
     * @template T
     * @param T $x
     * @return T
     */
    fn(mixed $x): mixed => $x; // Closure[pure]<T>(T):T

takes($id); // no issue
```

### Limitations

These cases are not supported yet.

A first-class callable of a generic function has the function's templates replaced by their bounds:

```php
<?php
/**
 * @template T
 * @param T $x
 * @return T
 */
function id(mixed $x): mixed { return $x; }

/**
 * @template T of int
 * @param T $x
 * @return T
 */
function intId(int $x): int { return $x; }

/** @param Closure<T of int>(T): T $f */
function takesBounded(Closure $f): void {}

takes(id(...));           // no issue: id(...) is Closure(mixed): mixed
takesBounded(intId(...)); // InvalidArgument: intId(...) is Closure(int): int
```

Conditional types, `T[K]` and `properties-of<T>` can't use the template of a callable type:

```php
<?php
/** @param Closure<T>(T): (T is int ? string : bool) $f */
function conditional(Closure $f): void {} // InvalidDocblock

/** @param Closure<T of array, K of key-of<T>>(T, K): T[K] $f */
function indexed(Closure $f): void {} // InvalidDocblock

/** @param Closure<T of object>(T): properties-of<T> $f */
function properties(Closure $f): void {} // InvalidDocblock
```

An untyped closure literal gets no parameter types from an expected generic callable:

```php
<?php
takesInt(fn($x) => $x); // no issue: $x is int
takes(fn($x) => $x);    // MissingClosureParamType: $x is mixed
```

A templated function that takes `callable(A): B` infers `B` from the bound of a generic callback's template:

```php
<?php
/**
 * @template A
 * @template B
 * @param callable(A): B $f
 * @param list<A> $xs
 * @return list<B>
 */
function map(callable $f, array $xs): array { return array_map($f, $xs); }

/** @param Closure<T>(T): T $id */
function mapBoth(Closure $id): void {
    map($id, [1, 2]);       // list<mixed>
    array_map($id, [1, 2]); // list{1|2, 1|2}
}
```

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
