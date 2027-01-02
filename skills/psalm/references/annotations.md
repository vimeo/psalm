# Annotations cheat sheet

Full reference: `docs/annotating_code/supported_annotations.md` and `docs/annotating_code/type_syntax/`.

## Prefixes

Write the plain tag wherever Psalm reads it with the same meaning: `@param`, `@return`, `@var`,
`@template`, `@template-covariant`, `@extends`, `@implements`, `@use`, `@param-out`, `@property`,
`@method`, `@mixin`, `@readonly`, `@api`, `@pure` (on functions), `@inheritors`, `@seal-properties`,
`@seal-methods`.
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
| `list<T>` | keys `0..n-1` without gaps |
| `non-empty-list<T>` | a list with at least one element; `$list[0]` is safe |
| `array{id: int, name?: string}` | shape: `name` is optional; other keys are not allowed |
| `array{id: int, ...<string, mixed>}` | shape that allows more keys |

A function that builds an array with fixed keys should return a shape. Name one used in several places with
`@psalm-type` and reuse it with `@psalm-import-type`:

```php
/** @psalm-type OrderRow = array{sku: string, qty: int} */
final class OrderImporter {}

/** @psalm-import-type OrderRow from OrderImporter */
final class OrderPrinter {}
```

More: `docs/annotating_code/type_syntax/array_types.md`. Scalars such as `non-empty-string`, `int<0, max>` and
`literal-string`, and `key-of<T>`, `value-of<T>`: the other pages of `docs/annotating_code/type_syntax/`.

## Generics

Details: `docs/annotating_code/templated_annotations.md`.

```php
/**
 * @template T of object
 * @param class-string<T> $class
 * @return T
 */
function make(string $class): object { … } // a check `$service instanceof $class` narrows to T
```

- `new Collection()` needs no annotation: Psalm infers `T` from how the function uses the object.
- Extending: `@extends Collection<User>`, `@implements IteratorAggregate<int, User>`, `@use SomeTrait<User>`.
- To accept `Collection<Child>` for `Collection<Parent>`: `@template-covariant T` on a class whose methods only return
  `T` (its constructor may take it), or `Collection<covariant Parent>` on one parameter. Any `Collection`: `Collection<*>`.
- A callable with its own templates: `Closure<T>(T): T` (`docs/annotating_code/type_syntax/callable_types.md`).
- A lower bound: `@template T super Cat` (with `of Animal` before or after it). A type argument must be a supertype of
  `Cat`, and a call joins `Cat` with what the arguments give (`keep(1)` is `1|Cat`). `@template U super T` on a method
  lets it add to an immutable `@template-covariant T` collection: `with(U $item): ImmutableList<U>`.

## Assertions and conditional types

- `@psalm-assert User $value`: the function throws unless `$value` is a `User`. `@psalm-assert-if-true` and
  `@psalm-assert-if-false`: it is when the function returns that. See `docs/annotating_code/adding_assertions.md`.
- `@return ($asString is true ? string : int)`: `docs/annotating_code/type_syntax/conditional_types.md`, and "Variable
  templates" in `docs/annotating_code/type_syntax/utility_types.md`.

## Other tags

- `@psalm-immutable`, `@pure`, `@psalm-capabilities`: `docs/annotating_code/purity_model.md`. Default values of the
  parameters of an immutable class's constructor must be pure: `new Options()` is `ImpureMethodCall` if that
  constructor has side effects.
- `@api` on a class: used from outside the analysed code, so its public members are not reported as unused.
- `@internal`: only for the symbol's top-level namespace. `@psalm-internal Vendor\Package` narrows it to that namespace.
- `/** @var Foo $x */` before an assignment overrides the inferred type without a check: only for a type a library
  guarantees but its signature doesn't say.
- `@param-out T $ref` for by-reference parameters.
- `@property` or `@psalm-seal-properties` on a class with `#[AllowDynamicProperties]` limits it to the listed properties.
  Without them Psalm accepts any property name and reads it as `mixed`.
