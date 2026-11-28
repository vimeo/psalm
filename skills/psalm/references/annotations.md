# Annotations cheat sheet

Full reference: `docs/annotating_code/supported_annotations.md` and `docs/annotating_code/type_syntax/`.

## Prefixes

Write the plain tag wherever Psalm reads it with the same meaning: `@param`, `@return`, `@var`,
`@template`, `@template-covariant`, `@extends`, `@implements`, `@use`, `@param-out`, `@property`,
`@method`, `@mixin`, `@readonly`, `@api`, `@pure` (on functions), `@seal-properties`, `@seal-methods`.
Other tools (IDEs, PHPStan, phpDocumentor) read them too.

The `@psalm-` prefix is for:

- tags with no plain form: `@psalm-assert`, `@psalm-assert-if-true`, `@psalm-assert-if-false`,
  `@psalm-type`, `@psalm-import-type`, `@psalm-immutable`, `@psalm-capabilities`, `@psalm-suppress`,
  `@psalm-trace`, `@psalm-check-type`, `@psalm-taint-*`;
- `@psalm-internal Vendor\Package`, which is stricter than the plain `@internal` (see below);
- a type another tool misreads: keep `@return array` for it and add `@psalm-return array{id: int}`. Psalm
  takes the `@psalm-` version.

## Placement

Psalm reads the docblock only where PHP attaches it, and skips a misplaced one silently:

```php
/**
 * @param list<int> $ids
 * @return list<int>
 */
#[Test]
public function ids(array $ids): array {}  // read: docblock above the attributes, one tag per line

#[Test]
/** @return list<int> */
public function ids(): array {}            // ignored: docblock after an attribute

/** @param list<int> $ids @return list<int> */
function ids(array $ids): array {}         // @return ignored: second tag on the same line
```

## Arrays

| Type | Means |
|---|---|
| `list<T>` | keys `0..n-1` without gaps. `array_filter()` and `unset()` break this, `array_values()` restores it |
| `non-empty-list<T>` | a list with at least one element; `$list[0]` is safe |
| `array<K, V>` | any keys of type `K` |
| `array{id: int, name?: string}` | shape: `id` always set, `name` optional; other keys are not allowed |
| `array{id: int, ...<string, mixed>}` | shape that allows more keys |
| `list{int, string}` | tuple |

A function that builds an array with fixed keys should return a shape, so that callers get typed values:

```php
/** @return array{sku: string, qty: int} */
function parseLine(string $line): array { … }
```

Name a shape used in several places with `@psalm-type` and reuse it with `@psalm-import-type`:

```php
/** @psalm-type OrderRow = array{sku: string, qty: int} */
final class OrderImporter {}

/** @psalm-import-type OrderRow from OrderImporter */
final class OrderPrinter {
    /** @param OrderRow $row */
    public function print(array $row): void {}
}
```

## Generics

```php
/**
 * @template T
 */
final class Collection
{
    /** @var list<T> */
    private array $items = [];

    /** @param T $item */
    public function add(mixed $item): void { $this->items[] = $item; }

    /** @return T|null */
    public function first(): mixed { return $this->items[0] ?? null; }
}

/** @return Collection<string> */
function names(): Collection { … }
```

- `new Collection()` without a constructor argument of type `T` is `Collection<mixed>`. Fix `T` on the
  assignment: `/** @var Collection<string> $names */ $names = new Collection();`.
- Extending: `@extends Collection<User>`, `@implements IteratorAggregate<int, User>`, `@use SomeTrait<User>`.
- A class name as an argument: `@param class-string<T> $class` with `@return T`. A container that looks
  the object up checks it, and Psalm narrows to `T` without a `@var`:
  `if (!$service instanceof $class) { throw … }`.
- `@template-covariant T` when `Collection<Child>` must be accepted where `Collection<Parent>` is expected;
  `T` may then only appear in return positions.
- A parameter that takes a `Collection` of any type: `Collection<*>`. What it returns as `T` has the
  template's bound (`mixed`, or `object` for `T of object`), and its `T` parameters accept nothing.
- A parameter that takes a `Collection` of `Parent` or of any subtype, for reading:
  `Collection<covariant Parent>`. Of `Child` or of any supertype, for writing:
  `Collection<contravariant Child>`.
- A callable whose each call infers its own templates: `Closure<T>(T): T`, `callable<T of int = 0>(T): T`
  (also `pure-Closure<T>`, `Closure[pure]<T>`). A closure literal declaring `@template`, an untyped
  `fn($x) => $x` given for one, and a first-class callable of a generic function (`id(...)`) have such a type;
  `fn(int $x): int => $x` is not accepted for `Closure<T>(T): T`. Its templates hide templates of the same name
  and can't have the name of a type alias (`InvalidDocblock`). A union of callables calls it with its templates at their bounds. Details:
  `docs/annotating_code/type_syntax/callable_types.md`.
- A lower bound: `@template T super Cat` (with `of Animal` before or after it). A `Cat` fits `T` inside the
  class or function, a type argument must be a supertype of `Cat`, and a call joins `Cat` with what the
  arguments give (`keep(1)` is `1|Cat`). A method template `@template U super T` lets a method add to an
  immutable `@template-covariant T` collection: `with(U $item): ImmutableList<U>`.
- Details: `docs/annotating_code/templated_annotations.md`.

## Assertions

A function that throws unless its argument has a type tells Psalm so with `@psalm-assert`:

```php
/** @psalm-assert User $value */
function assertUser(mixed $value): void
{
    if (!$value instanceof User) {
        throw new InvalidArgumentException('Expected a User');
    }
}

/** @psalm-assert-if-true non-empty-string $value */
function isFilled(?string $value): bool { return $value !== null && $value !== ''; }
```

`@psalm-assert-if-false` works the same way for a `false` result. Psalm infers simple assertions on its own
for functions that can't be overridden. See `docs/annotating_code/adding_assertions.md`.

## Conditional return types

```php
/** @return ($asString is true ? string : int) */
function id(bool $asString): string|int { … }

/**
 * @template T of object
 * @param class-string<T> $class
 * @return T
 */
function make(string $class): object { … }
```

## Scalar and utility types

`non-empty-string`, `numeric-string`, `class-string`, `literal-string`, `lowercase-string`,
`positive-int`, `non-negative-int`, `int<1, 100>`, `int<0, max>`, `'a'|'b'` literal unions,
`key-of<T>`, `value-of<T>`, `Foo::BAR_*` constants. See `docs/annotating_code/type_syntax/`.

## Properties and purity

- `@readonly` on a property: assignable only in the constructor. Prefer the native `readonly`.
- `@psalm-immutable` on a class: all properties read-only, methods may only read properties. The
  constructor must be pure too, default values of its parameters included:
  `__construct(Options $o = new Options())` and `$o ?? Options::default()` are `ImpureMethodCall` unless
  that constructor or factory is pure.
- `@pure` on a function: the result depends only on its arguments.
- `@psalm-capabilities read-props|io` lists the side effects a function may have (replaces
  `@psalm-mutation-free` and `@psalm-external-mutation-free`, which still work). See
  `docs/annotating_code/purity_model.md`.

## Dead-code annotations

- `@api` on a class: used from outside the analysed code; its public members are not reported as unused.
  Put it on the class rather than on single members. `@psalm-api` means the same to Psalm.
- `@internal` on a symbol: code outside the symbol's top-level namespace may not use it.
  `@psalm-internal Vendor\Package` narrows that to the given namespace or class. A violation is
  `InternalClass`, `InternalFunction`, `InternalMethod` or `InternalProperty`.

## Variables

- `/** @var Foo $x */` before an assignment overrides the inferred type without a check: for a value whose
  type a library guarantees but its signature doesn't say, and for fixing a template on `new`.
- `@param-out T $ref` for by-reference parameters.
