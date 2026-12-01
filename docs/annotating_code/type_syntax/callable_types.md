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
    $id(1);         // 1
    $id("a");       // 'a'
    $count(5);      // 5
    $count();       // 0
    $count("a");    // InvalidArgument
}
```

A union of generic callables that differ only in the names of their templates is called as one of them. Psalm calls
any other generic callable in a union, and a generic callback of `array_map()`, `array_filter()` or
`array_reduce()`, with each template at its bound:

```php
<?php
/**
 * @param Closure<T>(T): T|Closure<V>(V): V $same
 * @param Closure<T>(T): T|Closure<U of int>(U): list<U> $different
 * @param Closure<T>(T): T $id
 */
function unions(Closure $same, Closure $different, Closure $id): void {
    $same(1);               // 1
    $different(1);          // mixed
    array_map($id, [1, 2]); // list{mixed, mixed}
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

A template that no parameter names is chosen by no call, so a call gets its default or bound. A generic callable
given for it is compared at that type; a non-generic one must work for every type the template allows:

```php
<?php
/** @param Closure<T of int = 0>(): T $f */
function takesMaker(Closure $f): void {}

/** @param Closure<U of int = 0>(): U $g */
function forwardMaker(Closure $g): void {
    takesMaker($g); // no issue
}

takesMaker(fn(): int => 0); // InvalidArgument
```

A call may leave out any optional parameter given by name, and Psalm checks each such call. If the expected
callable has more than 8 groups of optional parameters that use a template and differ in type, Psalm reports a
generic callable given for it that differs in more than the names of its templates, instead of checking every call.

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

### Template names

The names of the templates don't matter when Psalm compares callables: `Closure<T>(T): T` and `Closure<U>(U): U`
accept each other. Psalm prints the names as written:

```
Closure<U>(U): U                       prints as Closure[impure]<U>(U):U
Closure<A>(A): Closure<B>(B): (A|B)    prints as Closure[impure]<A>(A):Closure[impure]<B>(B):(A|B)
```

If a type that replaces a template in a generic callable uses the name of a template the callable declares, Psalm
renames the template of the callable:

```php
<?php
/**
 * @template A
 * @param A $a
 * @return Closure<T>(T): list{A, T}
 */
function wrap(mixed $a): Closure {
    return fn(mixed $t): array => [$a, $t];
}

/**
 * @template T
 * @param T $t
 */
function wrapTemplate(mixed $t): void {
    wrap($t); // Closure[impure]<T2>(T2):list{T:fn-wraptemplate as mixed, T2}
}
```

A template of a callable type can't have the name of a template of the function, method or class it is written in,
nor of a type alias, imported ones included. A callable type in the signature of another one may declare a template
of the same name: it hides the outer template, and its own templates can't use the outer one in their bounds and
defaults:

```php
<?php
/**
 * @template T
 * @param T $x
 * @param Closure<T>(T): T $f
 */
function functionTemplate(mixed $x, Closure $f): void {} // InvalidDocblock (1)

/** @template T */
final class Box {
    /** @param Closure<T>(T): T $f */
    public function apply(Closure $f): void {} // InvalidDocblock (2)
}

/** @psalm-type Id = int */
final class Ids {
    /** @param Closure<Id>(Id): Id $f */
    public function apply(Closure $f): void {} // InvalidDocblock (3)
}

/** @param Closure<T>(T): Closure<T>(T): T $f */
function nested(Closure $f): void {
    $f(1)("a"); // 'a'
}

/** @param Closure<T>(T): Closure<U of T, T>(U, T): U $f */
function hidden(Closure $f): void {} // InvalidDocblock (4)
```

The messages:

1. The template T of a callable type has the name of a template of the function or method
2. The template T of a callable type has the name of a template of Box
3. The template Id of a callable type has the name of a type alias
4. The header of a callable type that declares the template T cannot use the template T of a callable type around it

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
function mapIds(Closure $id): void {
    map($id, [1, 2]); // list<mixed>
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
