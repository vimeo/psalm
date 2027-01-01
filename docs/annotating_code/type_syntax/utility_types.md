# Utility types

Utility types build a type from another type.

## key-of&lt;T&gt;

(Psalm 5.0+, and Psalm 3.3+ for class constants)

`key-of<T>` is the key type of an [array type](array_types.md):

```
key-of<array{a: int, b: string}>       // 'a'|'b'
key-of<array{a: int}|array{c: int}>    // 'a'|'c'
key-of<array<string, int>>             // string
key-of<string[]>                       // array-key
key-of<list<string>>                   // int<0, max>
key-of<Foo::MAP>                       // 'a'|'b', for const MAP = ['a' => 1, 'b' => 2]
```

With `@template T of array`, Psalm resolves `key-of<T>` for each call:

```php
<?php
/**
 * @template T of array
 * @param T $array
 * @return key-of<T>|null
 */
function findKey(array $array, string $key) {
    if (array_key_exists($key, $array)) {
        return $key; // no issue
    }
    foreach ($array as $k => $_) {
        return $k; // InvalidReturnStatement
    }
    return array_key_first($array); // no issue
}

$key = findKey(['x' => 1, 'y' => 2], 'x');
/** @psalm-trace $key */; // 'x'|'y'|null
```

In the function body, Psalm infers `key-of<T>` from `array_keys()`, `array_key_first()` and `array_key_last()`, and after an `array_key_exists()` or `isset()` check. It does not infer it for a `foreach` key, `key()` or `array_search()`.

## value-of&lt;T&gt;

(Psalm 5.0+, and Psalm 3.3+ for class constants)

`value-of<T>` is the value type of an [array type](array_types.md):

```
value-of<array{a: bool, b: int}>             // bool|int
value-of<array{a: bool}|array{c: string}>    // bool|string
value-of<list<float>>                        // float
value-of<string[]>                           // string
value-of<Foo::MAP>                           // 1|2, for const MAP = ['a' => 1, 'b' => 2]
```

With `@template T of array`, Psalm resolves `value-of<T>` for each call:

```php
<?php
/**
 * @template T of array
 * @param T $array
 * @param key-of<T> $key
 * @return value-of<T>|null
 */
function findValue(array $array, $key, mixed $value) {
    if (in_array($value, $array, true)) {
        return $value; // no issue
    }
    foreach ($array as $v) {
        return $v; // MixedReturnStatement
    }
    return $array[$key]; // no issue
}

$value = findValue(['x' => 1, 'y' => 's'], 'x', 1);
/** @psalm-trace $value */; // 's'|1|null
```

In the function body, Psalm infers `value-of<T>` from `array_values()`, from `$array[$key]` when `$key` is a `key-of<T>`, and after a strict `in_array()` check. It does not infer it for a `foreach` value, `reset()`, `end()` or `array_pop()`.

### Use with enumerations

For a [backed enum](https://www.php.net/manual/en/language.enumerations.backed.php), `value-of` is the union of the case values (int literals like `0|1` for an int-backed enum):

```php
<?php
enum Suit: string {
    case Hearts = 'H';
    case Spades = 'S';
}

/** @param value-of<Suit> $value */
function suit(string $value): Suit {
    return Suit::from($value);
}

suit('H'); // no issue
suit('X'); // InvalidArgument, expects 'H'|'S'
```

## properties-of&lt;T&gt;

(Psalm 5.0+)

`properties-of<T>` is an array shape with the names of the non-static properties of class `T` as keys and their types as values. Three variants keep only the properties of one visibility:

```php
<?php
final class User {
    public string $name = 'Ann';
    protected int $age = 42;
    private bool $admin = false;
    public static int $count = 0;

    /** @return properties-of<self> */
    public function toArray(): array {
        return get_object_vars($this); // no issue
    }

    /** @return list<key-of<properties-of<self>>> */
    public function columns(): array {
        return ['name', 'email']; // InvalidReturnStatement
    }
}
```

```
properties-of<User>              // array{admin: bool, age: int, name: string}
public-properties-of<User>       // array{name: string}
protected-properties-of<User>    // array{age: int}
private-properties-of<User>      // array{admin: bool}
```

### Sealed array support

Use a final class to get a sealed array. A class that is not final may have subclasses with more properties, so its array is unsealed:

```php
<?php
class A { public string $foo = 'foo!'; }
final class C { public float $baz = 2.1; }
```

```
properties-of<A>    // array{foo: string, ...<string, mixed>}
properties-of<C>    // array{baz: float}
```

### Use with templates

Psalm resolves `properties-of<T>` for each call. It cannot check a function body against it, so this example asserts the type with `@var`:

```php
<?php
/**
 * @template T of object
 * @param T $object
 * @return public-properties-of<T>
 */
function publicVars(object $object) {
    /** @var public-properties-of<T> */
    return get_object_vars($object);
}

$a = publicVars(new A());
/** @psalm-trace $a */; // array{foo: string, ...<string, mixed>}

$c = publicVars(new C());
/** @psalm-trace $c */; // array{baz: float}
```

`key-of` and `value-of` of `properties-of<T>` are those of the class `T` is at the call:

```php
<?php
/**
 * @template T of object
 * @param T $object
 * @param key-of<properties-of<T>> $name
 */
function read(object $object, string $name): mixed {
    return $object->$name;
}

read(new C(), 'baz'); // no issue
read(new C(), 'qux'); // InvalidArgument
```

## class-string-map&lt;T of Foo, T&gt;

`class-string-map<T of Foo, T>` is an array with class strings of `Foo` (or its subclasses) as keys. The value at a key `class-string<T>` is a `T`:

```php
<?php
interface Service {}
final class Mailer implements Service {}

final class Container {
    /** @var class-string-map<T of Service, T> */
    private array $services = [];

    /**
     * @template U of Service
     * @param U $service
     */
    public function set(Service $service): void {
        $this->services[$service::class] = $service;
    }

    /**
     * @template U of Service
     * @param class-string<U> $class
     * @return U|null
     */
    public function get(string $class): ?Service {
        return $this->services[$class] ?? null; // no issue
    }
}

$mailer = (new Container())->get(Mailer::class);
/** @psalm-trace $mailer */; // Mailer|null
```

If `$services` were an `array<class-string<Service>, Service>`, the `return` in `get()` would report `InvalidReturnStatement`, because Psalm would only know that the value is a `Service`.

`class-string-map<T, T>` has no bound, so it accepts the class strings of unrelated classes.

Only the first parameter of `class-string-map` declares a template. Psalm reports a bound like `T of Foo` anywhere else. Declare such templates with `@template`:

```php
<?php
class Foo {}

/** @param class-string-map<T of Foo, T> $a */ // no issue
function a(array $a): void {}

/** @param list<T of Foo> $b */ // InvalidDocblock
function b(array $b): void {}

/** @param class-string-map<string, T of Foo> $c */ // InvalidDocblock
function c(array $c): void {}
```

## `T[K]`

`T[K]` is the type of the value at offset `K` of the array type `T`. Offsets chain:

```
array{id: int, name: string}['name']         // string
array{id: int, name: string}['id'|'name']    // int|string
list<string>[0]                              // string
array<string, float>[string]                 // float
array{a: array{b: float}}['a']['b']          // float
array{id: int, ...}['name']                  // mixed
```

Wrap a union in parentheses to read an offset from it. A `null` member gives `null`, as in PHP:

```
(array{a: int}|array{a: string})['a']        // int|string
(array{a: int}|null)['a']                    // int|null
```

Psalm reports an offset that the type cannot have, and a type before the brackets that is not an array. A class name before the brackets takes purity arguments (`Foo[pure]`), not an offset:

```
array{id: int}['name']                       // InvalidDocblock
array{id: int}['id'|'name']                  // InvalidDocblock
list<int>['x']                               // InvalidDocblock
array<string, int>[0]                        // InvalidDocblock
(array{a: int}|string)['a']                  // InvalidDocblock
Foo['a']                                     // InvalidDocblock
```

### Type aliases, class constants and templates

The type before the brackets can also be a [type alias](#type-aliases), a class constant or a template. The offset can also be a class constant, a key type (`T[int]`) or a template:

```php
<?php
/** @psalm-type Row = array{id: int, name: string} */
final class Users
{
    public const ROLES = ['admin' => 1, 'user' => 2];

    /** @return Row['name'] */
    public function name(): string
    {
        return 'Ann';
    }

    /**
     * @template K of key-of<self::ROLES>
     * @param K $role
     * @return self::ROLES[K]
     */
    public function level(string $role): int
    {
        return self::ROLES[$role];
    }
}

/**
 * @template T of array
 * @template K of key-of<T>
 * @param T $array
 * @param K $key
 * @return T[K]
 */
function get(array $array, string|int $key): mixed
{
    return $array[$key];
}

$users = new Users();
$name = $users->name();
/** @psalm-trace $name */; // string
$level = $users->level('user');
/** @psalm-trace $level */; // 2
$users->level('guest'); // InvalidArgument

$id = get(['id' => 5, 'name' => 'Ann'], 'id');
/** @psalm-trace $id */; // 5
get(['id' => 5], 'name'); // InvalidArgument
```

Psalm resolves an offset of a template for each call. An offset that the argument does not have gives `mixed`. With `array{id: int, 1: string}` passed for `T`:

```
T['id']           // int
T[Columns::ID]    // int, for const ID = 'id'
T[int]            // string
T['id'|1]         // int|string
(?T)['id']        // int|null
T['name']         // mixed
```

Psalm reads a `null` offset as `''`, and `true` and `'1'` as `1`.

## Type aliases

[`@psalm-type`](../supported_annotations.md#psalm-type) names a type, so that you can reuse a complex type like an array shape. [`@psalm-import-type`](../supported_annotations.md#psalm-import-type) imports an alias from the class that declares it, under the same name or a new one:

```php
<?php
/**
 * @psalm-type PhoneType = array{phone: string}
 */
final class Phone {
    /** @return PhoneType */
    public function toArray(): array {
        return ['phone' => 'Nokia']; // no issue
    }
}

/**
 * @psalm-import-type PhoneType from Phone
 */
final class User {
    /** @return PhoneType */
    public function phone(): array {
        return ['phone' => 123]; // InvalidReturnStatement
    }
}

/**
 * @psalm-import-type PhoneType from Phone as ContactPhone
 */
final class Contact {
    /** @return ContactPhone */
    public function phone(): array {
        return (new Phone())->toArray(); // no issue
    }
}
```

An alias can refer to itself inside another type, directly or through other aliases, to describe data nested at any depth:

```php
<?php
/**
 * @psalm-type Input = array<string, string|Input>
 */
final class Query {
    /** @param Input $input */
    public static function show(array $input): void {
        foreach ($input as $value) {
            if (is_array($value)) {
                self::show($value); // no issue
            } else {
                echo $value; // string
            }
        }
    }
}

Query::show(['a' => 'x', 'b' => ['c' => ['d' => 'y']]]); // no issue
Query::show(['a' => ['b' => ['c' => 1]]]); // InvalidArgument

/**
 * @psalm-type Number = int|Number
 */
final class Wrong {} // InvalidDocblock: an alias needs another type, like an array, around itself

class Node {}

/**
 * @psalm-type Chain = array{item: parent, next?: Chain}
 */
class Step extends Node {} // no issue: `parent` is Node, also where another class imports Chain

/**
 * @psalm-type Link = array{item: static, next?: Link}
 */
abstract class Item {} // InvalidDocblock: an alias that refers to itself can't use static, so Link is mixed
```

Psalm declares the recursive types of PHP itself on `Psalm\RecursiveTypes`, a class that only exists for Psalm. `RequestInput` is a value of `$_GET`, `$_POST`, `$_COOKIE` and `$_REQUEST`:

```php
<?php
/**
 * @psalm-import-type RequestInput from Psalm\RecursiveTypes
 */
final class Search {
    /** @param RequestInput $value */
    public static function first(string|array $value): string {
        if (is_string($value)) {
            return $value;
        }

        $first = reset($value); // RequestInput|false: PHP may give an empty array

        return $first === false ? '' : self::first($first); // no issue
    }
}

echo Search::first($_GET['q'] ?? ''); // no issue
echo trim($_GET['q'] ?? ''); // PossiblyInvalidArgument: `?q[]=a` gives an array
```

## Variable templates

In a conditional return type, a parameter name stands for the type of the argument passed for it:

```php
<?php
/**
 * @return ($choose is true ? $a : $b)
 */
function pick(string $a, string $b, bool $choose): string {
    return $choose ? $a : $b;
}

$a = pick('a', 'b', true);
/** @psalm-trace $a */; // 'a'

$b = pick('a', 'b', false);
/** @psalm-trace $b */; // 'b'
```

This is short for a template per parameter (`@template TChoose of bool` with `@param TChoose $choose`, and the same for `$a` and `$b`) and `@return (TChoose is true ? TA : TB)`.
