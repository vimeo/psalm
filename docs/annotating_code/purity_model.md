# The Purity Model

Psalm describes what a function, method or closure may do as a set of **capabilities**:
permissions to perform particular side effects, such as writing a property or printing. The
model comes from Hack's [contexts and capabilities](https://docs.hhvm.com/hack/contexts-and-capabilities/introduction).
It replaces the three fixed levels of Psalm 6 (`@psalm-pure`, `@psalm-mutation-free` and
`@psalm-external-mutation-free`), which are now three points in a larger space.

This page explains how the model works. The annotations are listed in
[Supported Annotations](supported_annotations.md#purity-and-capabilities). The examples only
mark the issues they are about: Psalm also suggests annotations for the unannotated code in them
(see [Inferring annotations](#inferring-annotations)).

## Capabilities

| Capability         | Allows                                                                          |
|--------------------|---------------------------------------------------------------------------------|
| `read-props`       | reading properties of mutable objects, including `$this` (immutable objects never need it, nor objects the caller created with `new` from a class whose contract needs at most `read-props\|write-this-props\|write-refs`, or whose constructor can't keep a reference to them, see [Method calls](#method-calls)) |
| `write-this-props` | writing or unsetting properties of `$this`                                      |
| `write-props`      | writing or unsetting properties of any other object                             |
| `read-globals`     | reading static properties and superglobals, and binding `global` variables      |
| `write-globals`    | writing them, including through a bound `global` variable, and using `static` variables |
| `write-refs`       | writing through by-reference parameters and other references into another scope |
| `io`               | `echo`, `print`, `exit` with a message, and builtins with side effects (`random_int`, `file_put_contents`, …) |
| `time`             | reading the clock (`time`, `microtime`, `hrtime`, `date` and `getdate` without a timestamp, …) |
| `write-caches`     | writing caches, memoized values and telemetry, see [Caches](#caches)            |

Builtins touching process-wide state (`mt_rand`, `ini_set`, `spl_autoload_register`, …) need
`write-globals` instead of `io`.

### Caches

`write-caches` stands for writes whose contents don't change what the code computes: caches, memoized values,
lazily created helpers, counters and other telemetry, kept in global state or in the properties of objects. A
function-like declaring it may write global state and the properties of `$this` and of other objects, like one declaring
`write-globals|write-this-props|write-props`, but its callers only need `write-caches`, which `write-globals` includes.
This lets code that may not write global state or other objects, such as the methods of a class with
[`@psalm-taint-specialize`](../security_analysis/index.md), use caches. Psalm takes the declaration at its word: the body
of a function-like declaring `write-caches` may write any global state and any object, and call code needing them. After
a call needing `write-caches`, Psalm forgets what it knew about static and instance properties, as the call may have
written either. A function-like declaring `write-globals` may write global state only: it needs `write-props` or
`write-this-props` to write properties, and calls to it leave what Psalm knows about instance properties in place.

```php
<?php

final class Names
{
    /** @var array<string, string> */
    private static array $names = [];

    /** @psalm-capabilities read-globals|write-caches */
    public static function format(string $name): string
    {
        return self::$names[$name] ??= ucfirst($name);
    }
}

final class Connection {}

final class Mapper
{
    private ?Connection $connection = null;

    /** @psalm-capabilities read-props|write-caches */
    public function connection(): Connection
    {
        return $this->connection ??= new Connection(); // no issue
    }

    /** @psalm-capabilities read-props|write-globals */
    public function reset(): void
    {
        $this->connection = null; // ImpurePropertyAssignment
    }
}
```

Two names stand for the extremes: `pure` is the empty set, a
[pure function](https://en.wikipedia.org/wiki/Pure_function) whose result depends only on its
arguments, and `impure` is every capability. A set is written with `|` or commas:
`read-props|write-this-props`.

A function-like may only do something, or call something, when its own set contains every
capability that needs. Code without an annotation is `impure`: it may do anything, and nothing
inside it is checked.

Each name means that one capability only. Writing does not include reading, so `$this->n++`
needs `read-props|write-this-props`, and code that writes both `$this` and other objects needs
`write-this-props|write-props`. `write-props` does not include `write-this-props`, and
`write-globals` does not include `read-globals`. A plain assignment only needs the write
capability: `$this->n = 0` needs `write-this-props`, `Counter::$count = 0` needs `write-globals`.
Using `$this` at all needs `read-props` or `write-this-props`, so a setter returning `$this` may be
`write-this-props`.

```php
<?php
final class Counter {
    public static int $count = 0;
    private int $n = 0;

    /** @psalm-capabilities read-props|write-this-props */
    public function next(): int {
        return ++$this->n;
    }

    /** @psalm-capabilities write-this-props */
    public function nextWrong(): int {
        return ++$this->n; // ImpurePropertyFetch: The context is write-this-props but accessing a property on a mutable object requires read-props
    }
}

/** @psalm-capabilities read-globals */
function total(): int {
    return Counter::$count;
}

/** @psalm-capabilities read-globals */
function resetTotal(): int {
    Counter::$count = 0; // ImpureStaticProperty: The context is read-globals but writing a static property requires write-globals
    return 0;
}
```

### Global state

Values reached from global state stay bound to it. An object read from a static property, a
superglobal or a `global` variable, returned by a function that may read globals, or fetched from
such an object, can only have its properties written, its mutating methods called, or be passed
to a function that may write properties, by code that has `write-globals`. This makes
`read-globals` a read-only view of global state, like Hack's `readonly` values:

```php
<?php
final class Config {
    public string $env = "prod";
    public static ?Config $instance = null;
}

/** @psalm-capabilities read-globals */
function config(): ?Config {
    return Config::$instance;
}

/** @psalm-capabilities read-globals|write-props */
function tamper(): void {
    $config = config();
    if ($config !== null) {
        $config->env = "dev"; // ImpurePropertyAssignment: The context is write-props|read-globals but property assignment to Config::$env on an object reached from global state requires write-props|write-globals
    }
}
```

A new object the caller created (see [Method calls](#method-calls)) is not global state itself,
even when its constructor read global state, or when it is a clone of an object reached from
global state: writing its own properties is free. What it holds may be global state, so writing
another object through it, or calling a method that does, costs `write-globals` too.

## Annotations

Every purity annotation is a name for a capability set:

| Annotation                      | Used on                          | Capabilities                                       |
|---------------------------------|----------------------------------|----------------------------------------------------|
| `@psalm-pure`                   | function, method, class          | `pure`; on a class, properties can't be used at all |
| `@psalm-capabilities <set>`     | function, method, closure, class | `<set>`                                            |
| `@psalm-impure`                 | function, method                 | `impure`, written out                              |
| `@psalm-immutable`              | class                            | `read-props` for every method, and every property is readonly |
| `@psalm-mutable`                | class                            | `impure`, written out                              |
| `@psalm-mutation-free`          | function, method, class          | `read-props` (legacy)                              |
| `@psalm-external-mutation-free` | function, method, class          | `read-props\|write-this-props\|write-refs` (legacy) |
| none                            |                                  | `impure`                                           |

`@pure`, `@phpstan-pure`, `#[Psalm\Pure]` and `#[JetBrains\PhpStorm\Pure]` mean the same as
`@psalm-pure`; `#[Psalm\Immutable]` and `#[JetBrains\PhpStorm\Immutable]` the same as
`@psalm-immutable`; `#[Psalm\ExternalMutationFree]` the same as `@psalm-external-mutation-free`.
A `@psalm-capabilities` or `@psalm-impure` tag wins over `@pure`, `@phpstan-pure` and
`#[JetBrains\PhpStorm\Pure]` on the same function or method (and a class's purity tag over
`#[JetBrains\PhpStorm\Immutable]`), so a library can declare `pure` for other tools and
`read-props` for Psalm:

```php
<?php
interface Message {
    /**
     * @pure
     * @psalm-capabilities read-props
     */
    public function body(): string;
}

final class MyMessage implements Message {
    public function __construct(private string $body) {}

    public function body(): string {
        return $this->body; // no issue
    }
}
```

### Excluding capabilities

A set can also give the capabilities it excludes, each with `!` and joined with `&`:
`!write-globals` is every capability but `write-globals`, and `!io&!time` every capability but `io`
and `time`. Unlike a list, such a set also allows the capabilities later versions of Psalm add. It
is accepted wherever a set is: in `@psalm-capabilities`, closure, callable and iterable types,
purity arguments, the upper bound and default of a purity template, conditional capabilities and
type aliases.

`write-globals` includes `write-caches`, so `!write-globals` still allows calling code that
declares `write-caches`. Excluding `write-caches` excludes `write-globals` too: write
`!write-globals&!write-caches` to forbid both. Class contracts are not inherited, so each
subclass declares the set again:

```php
<?php
final class Names
{
    /** @var array<string, string> */
    private static array $names = [];

    /** @psalm-capabilities read-globals|write-caches */
    public static function format(string $name): string
    {
        return self::$names[$name] ??= ucfirst($name);
    }
}

/** @psalm-capabilities !write-globals */
abstract class Controller {}

/** @psalm-capabilities !write-globals */
final class TenantController extends Controller
{
    private static ?int $tenant = null;

    public function show(string $name): void
    {
        echo Names::format($name), time(); // no issue
    }

    public function switch(int $tenant): void
    {
        self::$tenant = $tenant; // ImpureStaticProperty: The context is !write-globals but writing a static property requires write-globals
    }
}

/** @psalm-capabilities !write-globals&!write-caches */
function render(string $name): string
{
    return Names::format($name); // ImpureMethodCall: The context is !write-globals&!write-caches but method Names::format requires read-globals|write-caches
}
```

A set written this way names no capability, so a function-like declaring it does not declare
`write-caches` and its body may not write global state. The list
`read-props|write-this-props|write-props|read-globals|write-refs|io|time|write-caches` holds the
same capabilities as `!write-globals`, but a function-like declaring the list declares
`write-caches`, and its body may write any global state (see [Caches](#caches)):

```php
<?php
final class State
{
    public static int $requests = 0;
}

/** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-refs|io|time|write-caches */
function countAsCacheWrite(): void
{
    State::$requests = 1; // no issue
}

/** @psalm-capabilities !write-globals */
function countRequest(): void
{
    State::$requests = 1; // ImpureStaticProperty: The context is !write-globals but writing a static property requires write-globals
}
```

`!` only goes before a capability: `!pure`, `!impure`, `!` before a type alias or a purity
template, exclusions joined with `|` or commas (`!io|!time`, `(!io)|io`), an exclusion in one of
several `@psalm-capabilities` tags, and sets mixing allowed and excluded capabilities
(`read-props|!io`) are reported as `InvalidDocblock`. So is the lower bound of a purity template
written this way, directly or through a type alias.

A type alias names a whole set, so it composes like any other set. `&` joins aliases of
exclusions: with `@psalm-type NoIo = !io` and `@psalm-type NoTime = !time`, `NoIo&NoTime` is
`!io&!time`. An imported alias can be joined with `&` only once Psalm has read the class defining
it; otherwise the intersection is reported as `InvalidDocblock`. `|` and several
`@psalm-capabilities` tags stay a union of sets: `NoIo|io` allows every capability, as `io` adds
what `NoIo` lacks.

Issue messages print the capabilities of a context by what it excludes when that takes fewer
names, and quote a declaration written this way as such. What an operation or a call requires,
types and suggested annotations always list the capabilities a set allows.

### Capability aliases

A capability set can be named once with a type alias and used in `@psalm-capabilities`, in
closure types and as a purity argument, like Hack's context constants. Aliases of other classes
are imported with `@psalm-import-type`:

```php
<?php
/** @psalm-type Storage = write-props|io */
final class Repo {
    /** @psalm-capabilities Storage */
    public function save(): void { echo "saved"; }
}

/** @psalm-import-type Storage from Repo */
final class Service {
    /**
     * @psalm-capabilities Storage
     * @param Closure[Storage](): void $after
     */
    public function run(Repo $repo, Closure $after): void {
        $repo->save();
        $after();
    }
}
```

### Conditional capabilities

What a call requires may depend on its arguments, like a conditional return type. Each call
requires the branch its arguments select. Where the arguments may go either way, or there is no
call (a callable taken from the function), it requires both. The body may do what either branch
allows.

```php
<?php
/** @psalm-capabilities ($seed is null ? io : pure) */
function makeId(?int $seed = null): int {
    return $seed ?? random_int(0, PHP_INT_MAX);
}

/** @psalm-pure */
function fromSeed(int $seed): int {
    return makeId($seed); // fine: $seed can't be null
}

/** @psalm-pure */
function fresh(): int {
    return makeId(); // ImpureFunctionCall: The context is pure but function call on makeid requires io
}
```

The condition may be about a parameter or a template. About a variadic parameter, it is about each
of its arguments, and holds when there are none. An argument that may be left out, like those of an
unpacked list that may be empty, may be the default value too.

An override must require no more than the overridden method for any arguments: it may have the
same conditions, with branches requiring no more, or fit every branch.

The constructor of `MongoDB\BSON\ObjectId` is stubbed this way: without an id it generates one
from the clock and a counter of the process, while given an id it only validates it.

### Closures

Closures don't need an annotation. Psalm infers their capabilities from their bodies and keeps
them in their type, for example `Closure[io](int): void` (see
[callable types](type_syntax/callable_types.md#pure-callables)). Creating a closure is not an
effect: a pure function may build and return an impure closure. Calling it, or passing it to a
parameter that expects fewer capabilities, is checked.

A closure that captures a variable by reference (`use (&$x)`) shares it with the enclosing
scope: reading it needs `read-props` and writing it `write-this-props`, as if it were a property
of the closure, so such a closure is not pure. The enclosing scope may still call it freely,
since the variable is its own, and only needs a capability when the variable is shared further:
`write-refs` for a by-reference parameter, `write-globals` for a global.

```php
<?php
/**
 * @psalm-pure
 * @param list<int> $numbers
 */
function sum(array $numbers): int {
    $total = 0;
    $add = function (int $value) use (&$total): void { $total += $value; };
    foreach ($numbers as $number) {
        $add($number); // fine: $total belongs to sum()
    }
    return $total;
}

/**
 * @psalm-pure
 * @param Closure[pure](int): void $callback
 */
function callWithOne(Closure $callback): int {
    $callback(1);
    return 1;
}

/** @psalm-pure */
function leak(): int {
    $total = 0;
    return callWithOne(function (int $value) use (&$total): void { $total += $value; }); // ArgumentTypeCoercion: Argument 1 of callWithOne expects Closure[pure](int):void, but parent type Closure[read-props|write-this-props](int):void provided
}
```

Likewise, an object the enclosing scope created and the closure captures, by value or by
reference, is state of the closure, as an object a class instance creates is its own. So are the
objects in a captured array the enclosing scope created, and the state of a closure that a closure
created in it captures. Writing that state, or calling a method that writes it, needs
`write-this-props`, and the enclosing scope may call the closure freely. An object the enclosing
scope did not create, like a parameter, belongs to someone else: writing it needs `write-props`.

## Class-level contracts

`@psalm-capabilities` on a class or interface is a contract for the class and for everything that
extends or implements it. Every method of the class gets those capabilities, and may declare fewer
but not more:

```php
<?php
/** @psalm-capabilities io */
final class Logger {
    public static int $level = 0;

    public function log(string $message): void {
        echo $message; // fine: the class allows io
    }

    /** @psalm-capabilities io|write-globals */
    public function setLevel(int $level): void { // ImpureFunctionCall: setLevel is marked @psalm-capabilities write-globals|io but its containing class allows fewer capabilities, @psalm-capabilities io
        self::$level = $level;
    }
}
```

A class extending or implementing one with a contract must have a contract that fits inside it;
otherwise Psalm reports [ImmutableDependency](../running_psalm/issues/ImmutableDependency.md).
A marker interface, declaring no method or property and inheriting none, is pure without an
annotation, as it does nothing; unlike an interface marked `@psalm-pure`, it caps none of its
implementers.
Abstract methods, and the methods of interfaces, have no body to infer anything from. If their
class has a contract, it says what every implementation may do. Otherwise each of them needs its
own annotation
([MissingAbstractPureAnnotation](../running_psalm/issues/MissingAbstractPureAnnotation.md)); use
`@psalm-impure` for one that may do anything:

```php
<?php // suggestPurityAnnotations="true"
/** @psalm-immutable */
abstract class Shape {
    abstract public function area(): float; // no issue: every implementation is capped at read-props
}

abstract class Job {
    abstract public function run(): void; // MissingAbstractPureAnnotation
}
```

## Restricting directories

[`<capabilityRestrictions>`](../running_psalm/configuration.md#capabilityrestrictions) in `psalm.xml` restricts what the
code of some directories may do, without annotating it. A long-lived worker (Laravel Octane, RoadRunner, Swoole,
FrankenPHP) can keep its request handling free of global state that would leak into the next request:

```xml
<capabilityRestrictions>
  <restriction capabilities="!write-globals">
    <directory name="src/App" />
  </restriction>
</capabilityRestrictions>
```

Psalm then reports [RestrictedCapability](../running_psalm/issues/RestrictedCapability.md) for each use of a forbidden
capability by the code of `src/App`, annotated or not: a statement, a call of code that uses it, or an annotation that
allows it. It follows the calls into the unannotated code of the project, and names the path to the use:

```php
<?php // src/Support/TenantContext.php
namespace Support;

class TenantContext
{
    private static ?int $current = null;

    public function set(int $id): void
    {
        self::$current = $id; // no issue: src/Support is not restricted
    }
}
```

```php
<?php // src/App/TenantController.php
namespace App;

use Support\TenantContext;

final class TenantController
{
    private static int $requests = 0;

    public function __construct(private TenantContext $context)
    {
    }

    public function switch(int $id): void
    {
        self::$requests++; // RestrictedCapability: App\TenantController::switch() needs write-globals: writes App\TenantController::$requests, but psalm.xml restricts this file to !write-globals
        $this->context->set($id); // RestrictedCapability: App\TenantController::switch() needs write-globals through Support\TenantContext::set(), which writes Support\TenantContext::$current (src/Support/TenantContext.php:10), but psalm.xml restricts this file to !write-globals
    }
}
```

`capabilities` is a set [excluding capabilities](#excluding-capabilities) or listing them. `!write-globals` lets the
restricted code call a memoizer that declares `write-caches`, and `!write-globals&!write-caches` doesn't (in
`psalm.xml`, `&` is written `&amp;`):

```php
<?php // src/Support/Names.php
namespace Support;

final class Names
{
    /** @var array<string, string> */
    private static array $names = [];

    /** @psalm-capabilities read-globals|write-caches */
    public static function format(string $name): string
    {
        return self::$names[$name] ??= ucfirst($name);
    }
}
```

```php
<?php // src/App/Greeter.php, restricted to !write-globals
namespace App;

use Support\Names;

final class Greeter
{
    public function greet(string $name): string
    {
        return 'Hello ' . Names::format($name); // no issue
    }
}
```

```php
<?php // src/Domain/Invoice.php, restricted to !write-globals&!write-caches
namespace Domain;

use Support\Names;

final class Invoice
{
    public function customer(string $name): string
    {
        return Names::format($name); // RestrictedCapability: Domain\Invoice::customer() needs write-caches: calls Support\Names::format(), but psalm.xml restricts this file to !write-globals&!write-caches
    }
}
```

### One report per cause

The code of a restricted file answers for what its own restriction forbids: a use is reported where it is, and the
restricted code calling it is not reported again. Restricting the directory of a writer turns the reports at its callers
into one at the write:

```php
<?php // src/App/Counter.php
namespace App;

final class Counter
{
    private static int $count = 0;

    public static function next(): int
    {
        return ++self::$count; // RestrictedCapability
    }
}

final class Page
{
    public function render(): string
    {
        return 'Visitor ' . Counter::next(); // no issue: reported in Counter::next()
    }
}
```

An annotation is taken at its word: a call of a function-like declaring a forbidden capability is reported at the
call, and a function-like or a [class contract](#class-level-contracts) of a restricted file that allows one is
reported at its declaration:

```php
<?php // src/App/Declared.php
namespace App;

final class Declared
{
    private static int $n = 0;

    /** @psalm-capabilities read-globals|write-globals */
    public static function bump(): int // RestrictedCapability: App\Declared::bump() is marked @psalm-capabilities read-globals|write-globals, which allows write-globals, but psalm.xml restricts this file to !write-globals
    {
        return ++self::$n;
    }
}

/** @psalm-capabilities read-props|write-globals */
final class Registry // RestrictedCapability
{
}
```

### Code Psalm doesn't analyse

Psalm follows the code it analyses, the project files. A call of unannotated code it doesn't analyse, such as the
libraries in `vendor`, an unknown callable or a function called by name, is not reported: it is not known to use
anything. A [stub](../running_psalm/configuration.md#stubs) that declares what a library method does makes its calls
count:

```php
<?php // stubs/Cache.phpstub
namespace Vendor;

final class Cache
{
    /** @psalm-capabilities write-globals */
    public static function forget(string $key): void {}
}
```

```php
<?php // src/App/UsesVendor.php
namespace App;

use Vendor\Cache;

final class UsesVendor
{
    public function save(string $key, string $value): void
    {
        Cache::put($key, $value); // no issue: Vendor\Cache::put() has no annotation and is not analysed
        Cache::forget($key); // RestrictedCapability: App\UsesVendor::save() needs write-globals: calls Vendor\Cache::forget(), but psalm.xml restricts this file to !write-globals
    }
}
```

### Overrides

A call of a method that a subclass may override, or of an interface method, counts what each override and
implementation in the project does. The issue names the one that uses the capability. The code of the
`<ignoreFiles>` of `<capabilityRestrictions>` is neither checked nor followed, so test doubles don't count:

```xml
<capabilityRestrictions>
  <ignoreFiles>
    <directory name="tests" />
  </ignoreFiles>
  <restriction capabilities="!write-globals">
    <directory name="src/App" />
  </restriction>
</capabilityRestrictions>
```

```php
<?php // src/Support/Job.php
namespace Support;

class Job
{
    public function run(): void
    {
    }
}

final class ImportJob extends Job
{
    private static int $imported = 0;

    #[\Override]
    public function run(): void
    {
        self::$imported++;
    }
}
```

```php
<?php // tests/FakeJob.php
namespace Tests;

final class FakeJob extends \Support\Job
{
    public static int $runs = 0;

    #[\Override]
    public function run(): void
    {
        self::$runs++; // no issue, and Worker::work() is not charged for it
    }
}
```

```php
<?php // src/App/Worker.php
namespace App;

use Support\Job;

final class Worker
{
    public function work(Job $job): void
    {
        $job->run(); // RestrictedCapability: App\Worker::work() needs write-globals through Support\Job::run() as Support\ImportJob::run(), which writes Support\ImportJob::$imported (src/Support/Job.php:18), but psalm.xml restricts this file to !write-globals
    }
}
```

The `<ignoreFiles>` of a `<restriction>` are different: their code is not checked, but the restricted code calling it
is charged for what it does.

### Objects of global state

An object under a static property, in a superglobal or in a variable `global` binds is global state: calling a method
that writes its own object writes global state, also through code that isn't restricted:

```php
<?php // src/Support/Session.php
namespace Support;

class Session
{
    /** @var array<string, string> */
    private array $data = [];

    public function put(string $key, string $value): void
    {
        $this->data[$key] = $value;
    }
}
```

```php
<?php // src/App/Login.php
namespace App;

use Support\Session;

final class Login
{
    public static ?Session $session = null;

    public function remember(Session $session): void
    {
        $session->put('user', 'ada'); // no issue: writes an object it is given
    }

    public function rememberGlobally(): void
    {
        self::$session?->put('user', 'ada'); // RestrictedCapability: App\Login::rememberGlobally() needs write-globals through Support\Session::put(), which writes $this->data (src/Support/Session.php:11), and the object is global state, but psalm.xml restricts this file to !write-globals
    }
}
```

A variable stays bound by `global` until `unset()`. After a branch that binds or unbinds it, it counts as bound.

### What a restriction doesn't find

A restriction reports what Psalm can show. It doesn't find writes through an object a callee returns, a local alias of
global state or an object of global state given to a callee without an annotation, the statements of a file outside
functions, which it doesn't check, or unannotated code Psalm doesn't analyse:

```php
<?php // src/App/Limits.php
namespace App;

final class Store
{
    /** @var list<string> */
    public static array $items = [];

    public static ?Store $instance = null;

    public int $count = 0;

    public static function fill(Store $store): void
    {
        $store->count++;
    }
}

Store::$items[] = 'boot'; // no issue: statements outside functions are not checked

final class Limits
{
    public static function container(): Store
    {
        return Store::$instance ?? new Store();
    }

    public function alias(): void
    {
        $store = Store::$instance;
        if ($store !== null) {
            $store->count++; // no issue: a local alias of global state
        }
    }

    public function returned(): void
    {
        self::container()->count++; // no issue: an object a callee returns
    }

    public function handed(): void
    {
        if (Store::$instance !== null) {
            Store::fill(Store::$instance); // no issue: an object of global state given to a callee that writes it
        }
    }
}
```

### What it reports from declarations

Declarations count as written. Builtins like `rand()`, `mt_rand()`, `shuffle()`, `str_shuffle()`, `array_rand()` and
`error_reporting()` need `write-globals`, as do the log methods of psr/log and monolog, which declare it. Creating a
closure or a first-class callable counts as running it, for the code that creates it:

```php
<?php // src/Support/Callbacks.php
namespace Support;

final class Callbacks
{
    private static int $calls = 0;

    public function callback(): \Closure
    {
        return static function (): void {
            self::$calls++;
        };
    }

    public function compare(int $a, int $b): int
    {
        self::$calls++;

        return $a <=> $b;
    }
}
```

```php
<?php // src/App/Lazy.php
namespace App;

use Support\Callbacks;

final class Lazy
{
    public function create(Callbacks $callbacks): \Closure
    {
        return $callbacks->callback(); // RestrictedCapability: App\Lazy::create() needs write-globals through Support\Callbacks::callback() → {closure} in Support\Callbacks::callback(), which writes Support\Callbacks::$calls (src/Support/Callbacks.php:11), but psalm.xml restricts this file to !write-globals
    }

    /** @param list<int> $ids */
    public function sort(array $ids, Callbacks $callbacks): array
    {
        usort($ids, $callbacks->compare(...)); // RestrictedCapability: App\Lazy::sort() needs write-globals through Support\Callbacks::compare(), which writes Support\Callbacks::$calls (src/Support/Callbacks.php:17), but psalm.xml restricts this file to !write-globals
        return $ids;
    }

    public function dice(): int
    {
        return mt_rand(1, 6); // RestrictedCapability: App\Lazy::dice() needs write-globals: calls mt_rand(), but psalm.xml restricts this file to !write-globals
    }
}
```

### Suppressing

`@psalm-suppress RestrictedCapability` on a statement, a function-like or a class, an
[`<issueHandlers>`](../running_psalm/dealing_with_code_issues.md#config-suppression) entry or the baseline silence a
known violation:

```php
<?php // src/App/Suppressed.php
namespace App;

final class Suppressed
{
    private static int $n = 0;

    public function bump(): void
    {
        /** @psalm-suppress RestrictedCapability */
        self::$n++; // no issue
    }
}
```

### Migrating from a plugin that reports static declarations

A plugin like Nextcloud's `StaticVarsChecker` reports every static property and `static` variable that is declared. A
restriction reports what writes global state instead, also through the code it calls, builtins like `ini_set()`,
superglobals and `global` variables, and ignores a static property that is only declared or read. Replace the plugin
and its issue handler:

```xml
<plugins>
  <plugin filename="build/psalm/StaticVarsChecker.php" />
</plugins>
<issueHandlers>
  <PluginIssue name="ImpureStaticProperty">
    <errorLevel type="suppress">
      <directory name="lib/private/legacy" />
    </errorLevel>
  </PluginIssue>
</issueHandlers>
```

with a restriction:

```xml
<capabilityRestrictions>
  <restriction capabilities="!write-globals">
    <directory name="apps" />
    <directory name="lib" />
    <ignoreFiles>
      <directory name="lib/private/legacy" />
    </ignoreFiles>
  </restriction>
</capabilityRestrictions>
```

`lib/private/legacy` is then not checked, and the restricted code calling it is charged for its writes. To keep its
callers quiet too, suppress the issue there instead:
`<RestrictedCapability><errorLevel type="suppress"><directory name="lib/private/legacy" /></errorLevel></RestrictedCapability>`.
Existing violations go to the [baseline](../running_psalm/dealing_with_code_issues.md#using-a-baseline-file).

## How calls are charged

A caller normally needs every capability of the function-likes it calls. Two kinds of calls are
charged more precisely.

### Method calls

A method that needs `write-this-props` writes its own `$this`, which may or may not be the
caller's. The call is charged according to the receiver:

- the caller's own `$this`, also when a call on it of a method returning its receiver gives it
  back (see [Fluent calls](#fluent-calls)): `write-this-props`;
- an object the caller created with `new`, from a class whose contract needs at most
  `read-props|write-this-props|write-refs`, or whose constructor can't keep a reference to it:
  nothing, as nobody else can see it change. The same holds for an object returned by a call of a
  function-like declaring [`@psalm-return-fresh`](#fresh-return-values);
- any other object, including a parameter, a property of `$this`, or an object returned by
  another call: `write-props`.

```php
<?php
/** @psalm-capabilities read-props|write-this-props */
final class Counter {
    private int $n = 0;

    public function inc(): void {
        $this->n++;
    }

    public function incTwice(): void {
        $this->inc(); // fine: costs write-this-props
        $this->inc();
    }

    public function get(): int {
        return $this->n;
    }
}

/** @psalm-pure */
function countTwice(): int {
    $counter = new Counter();
    $counter->inc(); // fine: $counter was created here
    $counter->inc();
    return $counter->get();
}

/** @psalm-capabilities read-props */
function bump(Counter $counter): int {
    $counter->inc(); // ImpureMethodCall: The context is read-props but method Counter::inc requires write-props
    return $counter->get();
}
```

Reading or unsetting a property gets the same waiver: it is free on an object the caller created
with `new`, from a class whose contract needs at most `read-props|write-this-props|write-refs`, as
nobody else can change it. Reading a property of any other mutable object, including `$this`, a
parameter or an object held in a property, costs `read-props`, whatever the class's contract:

```php
<?php
/** @psalm-capabilities read-props|write-this-props */
final class Tally {
    public int $n = 0;

    public function inc(): void {
        $this->n++;
    }
}

/** @psalm-pure */
function tallyTwice(): int {
    $tally = new Tally();
    $tally->inc();
    $tally->inc();
    return $tally->n; // fine: $tally was created here
}

/** @psalm-pure */
function currentTally(Tally $tally): int {
    return $tally->n; // ImpurePropertyFetch: The context is pure but accessing a property on a mutable object requires read-props
}
```

Without a class-level contract, calling a method on an object the caller created with `new`, and
reading or writing its properties, is still free, as long as the constructor can't keep a reference
to the new object anywhere. Only
three things can hand `$this` to someone else: writing another object (`write-props`), global state
(`write-globals`) or a by-reference parameter (`write-refs`). So a constructor that needs none of
these qualifies, and so does a class without a constructor:

```php
<?php
final class Greeting {
    /** @var list<string> */
    private array $words = [];

    /** @psalm-capabilities read-props */
    public function __construct(string $first) {
        $this->words[] = $first;
    }

    /** @psalm-capabilities read-props|write-this-props */
    public function add(string $word): void {
        $this->words[] = $word;
    }

    /** @psalm-capabilities read-props */
    public function text(): string {
        return implode(" ", $this->words);
    }
}

/** @psalm-pure */
function hello(): string {
    $greeting = new Greeting("hello");
    $greeting->add("world"); // fine: the constructor can't hand $greeting to anyone
    return $greeting->text();
}
```

A constructor without a purity annotation qualifies too when it is trivial: it does nothing, or only
assigns its parameters (or constant values) to properties its class declares, promoted ones included.
Such a constructor needs `write-this-props` without being annotated (nothing at all if it is empty), so
neither `new` nor its class needs an annotation for the waiver. Any other statement makes it non-trivial:
a call (`parent::__construct()` included), a by-reference parameter, a default value that creates an
object or calls something, a property with hooks or one the class doesn't declare before the
constructor, or `$this` stored anywhere. A constructor declared in a stub is never trivial: its body is
not what runs. A non-trivial constructor without an annotation may do
anything, as any unannotated method. So may a trivial constructor run for a class that redeclares one
of the properties it assigns with a hook (PHP 8.4), or by `new static()` / `new $class()` where the
class may be extended: the hook may do anything.

```php
<?php
final class Point {
    public int $z = 0;

    public function __construct(public int $x, public int $y) {}
}

/** @psalm-pure */
function lift(int $x, int $y): Point {
    $point = new Point($x, $y);
    $point->z = 1; // fine: Point's constructor is trivial
    return $point;
}
```

A constructor that may store `$this` somewhere loses the waiver. Here the constructor registers
every new object in a static property, so calling a method on the new object costs what it would
on any other one. The object is also reached from global state now, which adds `write-globals`:

```php
<?php
final class Registered {
    /** @var list<Registered> */
    public static array $all = [];

    public int $uses = 0;

    /** @psalm-capabilities read-globals|write-globals */
    public function __construct() {
        self::$all[] = $this;
    }

    /** @psalm-capabilities read-props|write-this-props */
    public function use(): void {
        $this->uses++;
    }
}

/** @psalm-capabilities read-globals|write-globals */
function register(): Registered {
    $registered = new Registered();
    $registered->use(); // ImpureMethodCall: The context is read-globals|write-globals but method Registered::use requires write-props|write-globals
    return $registered;
}
```

A constructor that writes another object, such as linking the new object to a parent passed to
it, or that writes a by-reference parameter, loses it the same way.

A `clone` is a new object too, by the same rule: the copy is free to mutate unless the class's
`__clone` needs `write-props`, `write-globals` or `write-refs`, and so may hand the copy to someone
else. A class-level contract keeps the waiver, for a clone as for a new object:

```php
<?php
final class Tracked {
    /** @var list<Tracked> */
    public static array $copies = [];

    public int $uses = 0;

    /** @psalm-capabilities read-props|read-globals|write-globals */
    public function __clone() {
        self::$copies[] = $this;
    }

    /** @psalm-capabilities read-props|write-this-props */
    public function use(): void {
        $this->uses++;
    }
}

/** @psalm-capabilities read-props|read-globals|write-globals */
function copyTracked(Tracked $tracked): Tracked {
    $copy = clone $tracked;
    $copy->use(); // ImpureMethodCall: The context is read-props|read-globals|write-globals but method Tracked::use requires write-props
    return $copy;
}
```

When the class isn't known exactly, there is no waiver: `new static()` in a class that may be
extended, and `new $class()`, may run the constructor of a subclass that keeps a reference:

```php
<?php
/** @psalm-consistent-constructor */
class Item {
    public int $count = 0;

    /** @psalm-capabilities read-props|write-this-props */
    public function bump(): void {
        $this->count++;
    }
}

/** @psalm-capabilities read-props|write-this-props */
function makeItem(): Item {
    $item = new Item();
    $item->bump(); // fine: an Item, whose constructor can't keep $item
    return $item;
}

/**
 * @param class-string<Item> $class
 * @psalm-capabilities read-props|write-this-props
 */
function makeAny(string $class): Item {
    $item = new $class();
    $item->bump(); // ImpureMethodCall: The context is read-props|write-this-props but method Item::bump requires write-props
    return $item;
}
```

This waiver covers calling methods, and writing and reading properties: reading a property of
such an object directly is free too, as calling a `read-props` method on it is. What the property
holds is another matter: reading a property of an object stored in it costs `read-props`, as that
object may be shared.

The `write-this-props` that a class purity template of the receiver is bound to
(`Doer[write-this-props]`, see [Purity templates](#purity-templates)) is charged the same way,
except that it is never waived for a new object. A receiver reached from
[global state](#global-state) also costs `write-globals`.

### Fresh return values

`@psalm-return-fresh` on a function-like says that it returns an object nothing else holds, such
as one it creates with `new`. Its callers may then mutate the returned object, iterate over it for
example, as freely as an object they create themselves.

Psalm checks each `return` statement: it must return an object created there, a generator, the
result of another call declaring `@psalm-return-fresh`, or a value holding no object (scalars, `null`
and arrays of them), like the `null` of `$found ? new Ids($ids) : null`. Anything else is an `InvalidReturnStatement`. An override of a method declaring it must
declare it too (`MethodSignatureMismatch`), as the callers of the overridden method rely on it.

```php
<?php
/** @implements Iterator<int, int> */
final class Ids implements Iterator {
    private int $i = 0;

    /** @param list<int> $ids */
    public function __construct(private readonly array $ids) {}

    /** @psalm-mutation-free */
    public function current(): int { return $this->ids[$this->i]; }

    /** @psalm-mutation-free */
    public function key(): int { return $this->i; }

    /** @psalm-capabilities read-props|write-this-props */
    public function next(): void { $this->i++; }

    /** @psalm-capabilities read-props|write-this-props */
    public function rewind(): void { $this->i = 0; }

    /** @psalm-mutation-free */
    public function valid(): bool { return isset($this->ids[$this->i]); }
}

/**
 * @param list<int> $ids
 * @psalm-return-fresh
 * @psalm-pure
 */
function load(array $ids): Ids {
    return new Ids($ids);
}

/** @psalm-pure */
function sum(): int {
    $sum = 0;
    foreach (load([1, 2]) as $id) { // fine: moving the new iterator along changes nothing else
        $sum += $id;
    }
    return $sum;
}
```

Without `@psalm-return-fresh`, iterating over `load()`'s result would need `write-props`, as the
iterator could be one that other code holds.

### Fluent calls

A method returns its receiver if it declares `@return $this`, or if no override can replace it
(it is private, final or in a final class) and each of its returns is `return $this;`. A call on
`$this` of such a method gives back `$this`, so a fluent chain on `$this` only mutates `$this`,
and so does writing a property of what the chain returns. `@return static` is not enough: the
method may return another instance of the class.

`@return $this` is a promise, checked like a return type: the method and every override of it may
only return `$this`, a call on it of another method returning its receiver, a call on it whose
arguments select the `$this` branch of the method's conditional return type, or a call giving back
its `$this` argument or what its callback returning `$this` returns (the callee returns a template
of its own that only these arguments bind); any other return is an
[InvalidReturnStatement](../running_psalm/issues/InvalidReturnStatement.md). A `$this` branch is
only trusted when no other branch accepts an instance of the class, and the method and its
overrides may then only return their receiver for an object no other branch accepts.
Psalm trusts the callee's signatures here: a conditional return type is not checked branch by
branch, a templated function returning a clone of its argument is not caught, and neither is a
callee that rebinds the callback to another object with `Closure::bind()`.

```php
<?php
abstract class Query {
    /** @var list<string> */
    private array $conditions = [];

    /**
     * @return $this
     * @psalm-capabilities read-props|write-this-props
     */
    public function where(string $condition): static {
        $this->conditions[] = $condition;
        return $this;
    }

    /** @psalm-capabilities read-props|write-this-props */
    public function whereBetween(string $from, string $to): static {
        return $this->where($from)->where($to); // fine: costs write-this-props
    }

    /** @psalm-capabilities read-props */
    public function copy(): static {
        return clone $this;
    }

    /** @psalm-capabilities read-props|write-this-props */
    public function copyWhere(string $condition): static {
        return $this->copy()->where($condition); // ImpureMethodCall: The context is read-props|write-this-props but method Query::where requires write-props
    }
}
```

```php
<?php
/**
 * @template T
 * @param T $value
 * @param callable(T): mixed $callback
 * @return T
 */
function tap($value, callable $callback) {
    $callback($value);
    return $value;
}

final class Config {
    /** @return $this */
    public function configure(): static {
        return tap($this, function (self $_config): void {}); // no issue
    }

    /** @return $this */
    public function copy(): static {
        return tap(clone $this, function (self $_config): void {}); // InvalidReturnStatement
    }
}
```

```php
<?php
final class Route {
    /** @return ($seconds is null ? int : $this) */
    public function lock(?int $seconds = null): int|static {
        return $seconds === null ? 0 : $this;
    }

    /** @return $this */
    public function withoutLock(): static {
        return $this->lock(0); // no issue
    }

    /** @return $this */
    public function inCallback(): static {
        return self::run(fn() => $this->withoutLock()); // no issue
    }

    /** @return $this */
    public function copy(): static {
        return self::run(fn() => clone $this); // InvalidReturnStatement
    }

    /**
     * @template R
     * @param callable(): R $callback
     * @return R
     */
    private static function run(callable $callback): mixed {
        return $callback();
    }
}
```

### By-reference arguments

A call to a function-like with `write-refs` does not cost `write-refs` itself. Each argument
passed by reference costs what writing it directly would cost: nothing for a local variable,
`write-refs` for one of the caller's own by-reference parameters, `write-this-props` for a property
of `$this`, `write-props` for another object's property, and `write-globals` for global state.
The callee itself still only has `write-refs`. This includes builtins such as `sort()`, so a pure
function may sort a local array.

```php
<?php
final class Stats {
    public static int $n = 0;
}

/** @psalm-capabilities write-refs */
function inc(int &$i): void {
    $i++;
}

/** @psalm-capabilities write-refs */
function update(int &$ref): void {
    $local = 0;
    inc($local);    // fine: $local belongs to update()
    inc($ref);      // fine: like writing $ref directly, costs write-refs
    // both reported on the next line:
    // ImpureStaticProperty: The context is write-refs but reading a static property requires read-globals
    // ImpureFunctionCall: The context is write-refs but function call on inc requires write-globals
    inc(Stats::$n);
}
```

### Implicit calls

Everything a function-like does is checked, including what happens implicitly: `clone` calls
`__clone`, string interpolation and casts call `__toString`, `$object()` calls `__invoke`, array
access on objects calls the `ArrayAccess` methods, `throw new` and `new $className` call the
constructor (an unknown class may do anything), and `foreach` over an object calls its iteration
methods (see [Iterators and generators](#iterators-and-generators)). A callable string or array
whose target is not known may do anything, so a pure function may not call one.

### Destructors

Destroying an object calls its destructor, where the object dies. So a pure function may not
hold, in a local variable, an object it created with `new` whose `__destruct` has effects, unless
the object leaves the function (returned, stored, passed on, captured). Nor may it `unset()` a
variable, property or array element holding such an object, overwrite one by assigning it, or
discard one (`new Guard();`).

Only the declared destructors of the known classes of the dropped value count: a `mixed`,
`object` or template value is not charged. A property is assumed to hold nothing yet in its
class's constructor (and to be kept by the original in `__clone`), and a variable first assigned
in a loop body to hold a value like the one assigned when it is assigned again, the previous
iteration's.

### Parameter default values

Parameter default values are evaluated like in Hack: with no capabilities at all, or with
`read-globals|write-globals` when the function-like has `write-globals`, whatever else it may do.
Only function-likes without a purity annotation may use anything in a default value, so `new` in
the defaults of unannotated code stays free.

## Purity templates

Sometimes what a function does depends on what it is given: `array_map()` is pure when its
callback is pure. A **purity template** is a template parameter whose value is a capability set
instead of a type. It is declared with
[`@psalm-purity-template`](supported_annotations.md#psalm-purity-template).

### Binding a purity template

Purity arguments are written in square brackets, before any type arguments, as in Hack:

- `Closure[P](int): int`, `callable[pure](): void`: the purity of a callable;
- `Handler[pure]`, `Box[io]<int>`: the purity argument of a class with a purity template;
- `@extends Handler[pure]`, `@implements Iterator[pure]<int, string>`: a subclass binding it.

The purity templates of a class come after its type templates, whatever the order of the
`@template` and `@psalm-purity-template` tags. A class with `@template T` and
`@psalm-purity-template P` is used as `Box[pure]<int>`, as `Box<int>` for its default purity, or
as `Box[pure]` for its default type arguments. Several purity arguments are separated by commas
(`Pair[pure, io]<int>`), and each is a capability set (`write-props|io`) or a purity template.
An empty set is written `pure`; `Handler[]` is an array of `Handler`.

Purity templates are covariant: a `Handler[pure]` can be used where a `Handler[io]` is expected.

The bounds of type templates may use purity templates, which are then inferred with them: a
class with `@template TIterator as Traversable[P]<K, V>` and `@psalm-purity-template P`,
constructed with a `Generator[pure]<int, string, mixed, void>`, is a
`Foo[pure]<int, string, Generator[pure]<int, string, mixed, void>>`.

### `@psalm-purity-from-template`

[`@psalm-purity-from-template P`](supported_annotations.md#psalm-purity-from-template) says that
each call needs the function-like's own capabilities plus whatever `P` is bound to at that call.
Inside the body, calling a closure whose purity is `P` is not an effect: each caller pays for it,
like with Hack's `[ctx $f]` contexts. It works for functions, methods, static methods and constructors. `P` may be a purity template of
the function-like or of its class, or a type template bound to a closure or callable type.

With a class-level template, subclasses decide the purity:

```php
<?php
/** @psalm-purity-template P */
abstract class Handler {
    /**
     * @psalm-pure
     * @psalm-purity-from-template P
     */
    abstract public function handle(string $input): string;
}

/** @extends Handler[pure] */
final class Upper extends Handler {
    /** @psalm-pure */
    public function handle(string $input): string {
        return strtoupper($input);
    }
}

/** @extends Handler[io] */
final class Printer extends Handler {
    /** @psalm-capabilities io */
    public function handle(string $input): string {
        echo $input;
        return $input;
    }
}

/** @psalm-pure */
function viaUpper(Upper $handler): string {
    return $handler->handle('a'); // fine: Upper binds P to pure
}

/**
 * @psalm-pure
 * @param Handler[pure] $handler
 */
function viaPureHandler(Handler $handler): string {
    return $handler->handle('a'); // fine
}

/**
 * @psalm-pure
 * @psalm-purity-template Q
 * @param Handler[Q] $handler
 * @psalm-purity-from-template Q
 */
function viaSomeHandler(Handler $handler): string {
    return $handler->handle('a'); // fine: pure when given an Upper, io when given a Printer
}

/** @psalm-pure */
function viaAnyHandler(Handler $handler): string {
    return $handler->handle('a'); // ImpureMethodCall: The context is pure but method Handler::handle requires impure
}
```

With a function-level template, the closures passed in decide the purity:

```php
<?php
/**
 * @psalm-pure
 * @psalm-purity-template P
 * @param Closure[P](int): int $callback
 * @psalm-purity-from-template P
 */
function apply(Closure $callback): int {
    return $callback(1);
}

/** @psalm-pure */
function usePure(): int {
    return apply(fn(int $x): int => $x + 1); // fine: the closure is pure
}

/** @psalm-capabilities io */
function useIo(): int {
    return apply(function (int $x): int { echo $x; return $x; }); // fine: the call costs io
}

/** @psalm-pure */
function usePrinting(): int {
    return apply(function (int $x): int { echo $x; return $x; }); // ImpureFunctionCall: The context is pure but function call on apply requires io
}
```

A type template bound to a closure type carries the closure's purity, so it works with
`@psalm-purity-from-template` too:

```php
<?php
/**
 * @template T of callable(): void
 */
final class Deferred {
    /** @var T */
    private $callback;

    /**
     * @param T $callback
     * @psalm-capabilities write-this-props
     */
    public function __construct($callback) {
        $this->callback = $callback;
    }

    /**
     * @psalm-capabilities read-props
     * @psalm-purity-from-template T
     */
    public function run(): void {
        ($this->callback)();
    }
}

/**
 * @psalm-capabilities read-props
 * @param Deferred<pure-Closure(): void> $deferred
 */
function runPure(Deferred $deferred): void {
    $deferred->run(); // fine: T is a pure closure
}
```

### The `_` shorthand

The common case, a function whose purity follows one closure parameter, needs no named template:
`Closure[_](...)` or `callable[_](...)` in a `@param` type declares one, and the function takes
its purity from that parameter, like Hack's `(function()[_]: T) $f`. This is the same `apply()` as
above:

```php
<?php
/**
 * @psalm-pure
 * @param Closure[_](int): int $callback
 */
function apply(Closure $callback): int {
    return $callback(1);
}
```

`_` may appear anywhere in a parameter's type (`list<Closure[_](int): int>`,
`Traversable[_]<int, string>`). Every `_` in one parameter's type stands for the same template,
which has no name of its own, so it never clashes with a template declared in the docblock. `_`
can only be used in `@param` types: in `@return`, `@param-out`, `@psalm-assert`, `@var`,
`@property` or `@template` bounds it has no parameter to stand for.

On a promoted constructor parameter, `_` makes `new` take the purity of the closure passed for
it, as for any other parameter. The property, though, outlives that call, so its type uses the
template's bound: here `$f` is an `impure-Closure(): int`, and calling it needs every capability,
whatever closure was passed.

```php
<?php
final class Holder {
    /**
     * @psalm-pure
     * @param Closure[_](): int $f
     */
    public function __construct(public Closure $f) {}
}
```

To keep the closure's purity in the property, use a class purity template instead
(`@psalm-purity-template P` on the class, `@param Closure[P](): int $f` on the constructor): then
`new Holder(fn(): int => 1)` is a `Holder[pure]`, whose `$f` is a pure closure.

The parameters of an `@method` may use `_` too. A call to such a method needs what `__call` (or
`__callStatic`) needs, plus the capabilities of the closures passed for its `_` parameters:

```php
<?php
/**
 * @method int run(Closure[_](): int $callback)
 */
final class Runner {
    /** @psalm-pure */
    public function __call(string $name, array $args): int { return 1; }
}

/** @psalm-pure */
function usePure(Runner $runner): int {
    return $runner->run(fn(): int => 1); // fine: the closure is pure
}
```

### Defaults and bounds

The bounds of a purity template are written as a chain, `lower <= Name(default) <= upper`, where
every part but the name is optional:

- the upper bound is the most a value may need (`impure` when left out): `P <= write-props|io`;
- on a class, the lower bound is what every value needs, which the methods depending on the
  template may then use unconditionally: `write-this-props <= C`;
- the default, in parentheses, applies to subclasses that don't bind the template: `C(pure)`.

Type templates take their default after `=` instead (`@template T of Bound = Default`), and it also
applies to generic types that leave the template out, see [Template defaults](templated_annotations.md#template-defaults).

Several templates can be declared in one tag, separated by commas (`P <= io, Q`). In a chain with
a single bound, the side that is a capability is the bound: `io <= C` is a lower bound and
`C <= io` an upper bound. A type alias used as a lower bound needs the upper bound written out
as well (`Alias <= C <= impure`). In Hack these are the bounds and default of a context
constant, with the keywords reversed as contexts are types:
`abstract const ctx C super [write_props, io] as [write_this_props] = [write_this_props]`.

A binding must include the lower bound itself: `Doer[io]` is rejected, write `Doer[write-this-props|io]`.

```php
<?php
/** @psalm-purity-template write-this-props <= C(write-this-props) <= write-this-props|write-props|io */
abstract class Doer {
    public int $runs = 0;

    /**
     * @psalm-capabilities read-props
     * @psalm-purity-from-template C
     */
    public function run(): int {
        $this->runs++; // fine: every C includes write-this-props
        return $this->runs;
    }
}

/** @extends Doer[write-this-props|io] */
final class LoudDoer extends Doer {} // fine: between the bounds

/** @extends Doer[write-globals] */
final class GlobalDoer extends Doer {} // InvalidTemplateParam: Extended template param C expects type write-this-props|write-props|io, type write-globals given

/** @extends Doer[pure] */
final class PureDoer extends Doer {} // InvalidTemplateParam: Extended template param C must include at least write-this-props, pure given

final class DefaultDoer extends Doer {} // C is write-this-props
```

### Constructors

A constructor may take its purity from a class purity template. `new Sub()` then costs what `Sub`
binds the template to, or its default or upper bound when `Sub` doesn't bind it, and
`new static()` costs the template itself, as it may instantiate any class extending the class.

`new` can also bind a class purity template from what the constructor is given. A parameter
typed `Closure[P]` binds it from the purity of a closure. To bind it from the *kind* of argument
instead, give the constructor a `@return`: the type of the `new` expression, which is the class
itself with its template and purity arguments. Like any return type, it may be conditional.
`ArrayObject` and `ArrayIterator` are declared this way: their mutators only write the object
itself when it stores an array, but also write the object it wraps when given one. A class like
them can say so:

```php
<?php
/**
 * @template TValue
 * @psalm-purity-template TStorage(write-props) <= write-props
 * @psalm-capabilities read-props|write-this-props
 */
final class Store {
    private int $writes = 0;

    /**
     * @param array<TValue>|object $storage
     * @return ($storage is array ? Store[pure]<TValue> : Store[write-props]<TValue>)
     * @psalm-pure
     */
    public function __construct(array|object $storage = []) {}

    /**
     * @param TValue $value
     * @psalm-purity-from-template TStorage
     */
    public function add($value): void {
        $this->writes++;
    }
}

/** @psalm-pure */
function fromArray(): int {
    $store = new Store([1]); // Store[pure]<int>
    $store->add(2); // fine: TStorage is pure, and $store was created here
    return 1;
}

/** @psalm-pure */
function fromObject(stdClass $object): int {
    $store = new Store($object); // Store[write-props]<mixed>
    $store->add(1); // ImpureMethodCall: The context is pure but method Store::add requires write-props
    return 1;
}
```

An argument that may be either an array or an object gives the union of both types, so calling
`add()` on the result costs `write-props`. A `@return` without a condition binds type templates
the same way: with `@return Box<int>` on its constructor, `new Box()` is a `Box<int>`.

A condition can also be given to each purity argument, inside the brackets, and a branch may be a
purity template of the constructor, bound from the argument. With
`@param array<K, V>|Container[PP]<K, V> $param` and `@return self[$param is array ? pure : PP]<K, V>`,
`new Wrapper($container)` takes the purity argument of `$container`, `io` for a
`Container[io]<string, int>`. Such conditional purity arguments are resolved per call in the
`@return` of any function or method, also nested (`list<Box[$x is array ? pure : io]<int>>`), and in
`@psalm-self-out`.

The `@return` of a constructor may only name its own class (or `self` or `static`); anything else
is an `InvalidDocblock`. Since it names the class itself, a subclass inheriting the constructor,
and `new static()` in a class that isn't final, get the type `new` would give without it.

### Iterators and generators

`Traversable`, `Iterator`, `IteratorAggregate` and `Generator` have a purity template besides
their key and value templates, `TPurity`: what iterating over them may do.
`Iterator[pure]<int, string>` can be iterated by a pure function, and
`Generator[io]<int, int, mixed, void>` prints when consumed. It defaults to `impure`, so
`Iterator<int, string>` still means an iterator about which nothing is known.

Iterating over a value known only by one of these types costs its `TPurity` and nothing else: a
pure function may consume any `Iterator[pure]<int, string>` or
`Generator[pure]<int, int, mixed, mixed>`, including one it was given (where a generator is
paused is internal engine state). Iterating over an object of an iterator class calls that
class's own methods (`rewind`, `valid`, `current`, `key`, `next`, or `getIterator()` and then the
methods of the iterator it returns, which counts as new), so it costs what they need like any
other [method call](#method-calls).

`iterable` has a purity too: `iterable[pure]<int, string>` accepts arrays (iterating over an array
does nothing) and `Traversable[pure]<int, string>`, and a pure function may iterate over it. A
plain `iterable<int, string>` is `iterable[impure]<int, string>`, since it may be any
`Traversable`. The purity of an `iterable` parameter may be a purity template
(`iterable[P]<int, string>`), bound by each call to what iterating over the argument does.

A generator function-like with a purity annotation binds the `TPurity` of the `Generator` (or
`Iterator`, `Traversable`) it returns, or the purity of the `iterable` it returns, to its own
capabilities and purity templates, which every call resolves: consuming the generator costs what
running its body costs.

```php
<?php
/**
 * @psalm-pure
 * @param Closure[_](): int $f
 * @return Generator<int, int>
 */
function map(Closure $f): Generator { yield $f(); return 0; }

/** @psalm-pure */
function sum(): int {
    $total = 0;
    foreach (map(fn(): int => 1) as $x) { // fine: a Generator[pure]<int, int, mixed, mixed>
        $total += $x;
    }
    return $total;
}

/**
 * @psalm-pure
 * @param Generator[io]<int, int> $generator for example map(function (): int { echo "x"; return 1; })
 */
function printAll(Generator $generator): int {
    foreach ($generator as $x) {} // ImpureMethodCall: The context is pure but iterating over Generator[io]<int, int, mixed, mixed> requires io
    return 0;
}
```

Neither yielding a value nor sending one to a generator is an effect: what the code at the other end
does with it is its own. But an object handed over like that is held by that code while this one goes
on, so if it was created here, it is no longer exclusively its own: writing it afterwards needs
`write-props`, and reading it `read-props`. Objects held by the value, and other variables holding
the object, are handed over too. The same goes for a `Fiber`: see
[Builtins taking callbacks](#builtins-taking-callbacks).

```php
<?php
final class Counter { public int $count = 0; }

/**
 * @psalm-pure
 * @return Generator<int, Counter>
 */
function counters(): Generator {
    $counter = new Counter();
    $counter->count = 1; // fine: $counter belongs to counters()
    yield $counter; // fine
    $counter->count = 2; // ImpurePropertyAssignment: The context is pure but property assignment to Counter::$count requires write-props
}
```

Psalm sees the hand-offs of the closures and first-class callables it knows the code of. It doesn't
see those of a callable the function is given:

```php
<?php
final class Counter { public int $count = 0; }

/** @psalm-pure */
function known(): int {
    $counter = new Counter();
    $suspend = Fiber::suspend(...);
    $suspend($counter);
    $counter->count = 2; // ImpurePropertyAssignment
    return 1;
}

/**
 * @psalm-pure
 * @param Closure[pure](Counter): void $suspend
 */
function given(Closure $suspend): int {
    $counter = new Counter();
    $suspend($counter); // may be Fiber::suspend(...)
    $counter->count = 2; // no issue
    return 1;
}
```

A class implementing `Iterator` or `IteratorAggregate` may bind `TPurity` in its `@implements`
(`@implements Iterator[pure]<int, string>`); its iteration methods (or its `getIterator()` and
what that returns) must then fit the binding. A class that doesn't bind it gets it from those
methods, as whoever iterates over it sees them: a method writing the iterator's own properties
makes it `write-this-props|write-props`. So `MyIterator` is accepted where
`Iterator[pure]<int, string>` is expected exactly when its iteration methods are pure.

The SPL iterators wrapping another one (`IteratorIterator`, `FilterIterator`,
`CallbackFilterIterator`, `LimitIterator`, `NoRewindIterator`, `InfiniteIterator`) have a
`TPurity` too, bound at construction to what iterating over the inner iterator (and calling the
callback of a `CallbackFilterIterator`) does: `new CallbackFilterIterator(gen(), fn(int $v): bool => $v > 0)`
is a `CallbackFilterIterator[pure]<...>` when `gen()` returns a `Generator[pure]<...>`. A subclass of
`FilterIterator` that doesn't bind `TPurity` iterates impurely, whatever its `accept()` does.

### Builtins taking callbacks

The builtins that call the closures they are given work the same way: `array_map`, `usort`,
`preg_replace_callback`, `ArrayObject::uasort`, `Ds\Vector::map`, … need what their callbacks
need and nothing else, and `iterator_to_array` and `iterator_count` what iterating over their
argument does. `Fiber` has a purity template for what its callback does, which starting or
resuming the fiber, or throwing into it, costs, like consuming a generator. `Fiber::suspend()` is
free like `yield`, and the objects handed over by it, or to the fiber, are like those handed over by
a generator or to it (see [Iterators and generators](#iterators-and-generators)). `Closure::bind()` and `bindTo()` keep the type of the closure they
rebind, and `$closure->call($newThis, ...)` is a call of the closure that writes `$newThis`
where the closure writes `$this`.

## Overrides

An override may need fewer capabilities than the method it overrides, never more. This holds for
every capability, and for interface methods as well as parent class methods:

```php
<?php
/** @psalm-immutable */
interface Shape {
    /** @psalm-capabilities read-props */
    public function area(): float;
}

/** @psalm-immutable */
final class Square implements Shape {
    public function __construct(private float $side) {}

    public function area(): float { // fine: read-props, like Shape::area
        return $this->side * $this->side;
    }
}

/** @psalm-pure */
final class Unit implements Shape {
    public function area(): float { // fine: pure needs less than read-props
        return 1.0;
    }
}

// both reported on the class name:
// ImmutableDependency: Shape is marked with @psalm-immutable, but LoggedUnit is not
// ImmutableDependency: Shape::area is read-props, but LoggedUnit::area additionally requires io
/** @psalm-capabilities io */
final class LoggedUnit implements Shape {
    public function area(): float {
        echo 'area';
        return 1.0;
    }
}
```

[ImmutableDependency](../running_psalm/issues/ImmutableDependency.md) is a level 1 issue, so it is
reported as info at the default level 2.

A subclass may bind a class purity template of its parent to one of its own
(`@psalm-purity-template P` with `@extends Filter[P]`), which each `new` then binds, possibly to
`pure`. So an override of a method with `@psalm-purity-from-template` may use the template only as
the parent does: what it needs unconditionally must fit what the parent's method needs
unconditionally, plus the template's lower bound. This is like overrides in Hack, which may only
use an abstract context constant through `this::C`.

## Property refinements after calls

By default Psalm remembers what it knows about object properties across calls. With
[`rememberPropertyAssignmentsAfterCall="false"`](../running_psalm/configuration.md#rememberpropertyassignmentsaftercall),
it forgets refinements after a call, but only those the call could invalidate:

| The callee may use                | Psalm forgets refinements of                      |
|-----------------------------------|---------------------------------------------------|
| `write-this-props` or `write-props` | properties of mutable objects                   |
| `write-globals`                   | static properties and superglobals                |
| none of these                     | nothing                                           |

This applies to function calls, method calls, static calls and `new`. After `Fiber::suspend()`, `yield` and
`yield from`, Psalm forgets all of these: the rest of the program runs before the function resumes. With
`rememberPropertyAssignmentsAfterCall="false"`, this code reports one issue:

```php
<?php // rememberPropertyAssignmentsAfterCall="false"
final class Order {
    public ?int $total = null;
    public static ?string $currency = null;
}

/** @psalm-capabilities read-globals */
function currencyIsSet(): bool {
    return Order::$currency !== null;
}

/** @psalm-capabilities write-props */
function clear(Order $order): void {
    $order->total = null;
}

function kept(Order $order): int {
    if ($order->total === null) {
        return 0;
    }
    currencyIsSet();
    return $order->total; // fine: currencyIsSet() can't write properties
}

function forgotten(Order $order, Order $other): int {
    if ($order->total === null) {
        return 0;
    }
    clear($other);
    return $order->total; // NullableReturnStatement: clear() may have written $order->total
}
```

## Inferring annotations

Psalm infers the capabilities of unannotated code from its body and the callees it uses. It does
so as a fixpoint over the call graph, after the whole codebase has been analysed: a function-like
that only calls pure function-likes, annotated or inferred, is pure itself, whatever the order in
which they are declared, and mutual recursion, recursive closures and closures assigned to a
variable are handled. When [`suggestPurityAnnotations`](../running_psalm/configuration.md#suggestpurityannotations)
is enabled, it reports code that could be annotated:

- [MissingPureAnnotation](../running_psalm/issues/MissingPureAnnotation.md): a function or method
  that could have `@psalm-pure` or `@psalm-capabilities`;
- [MissingImmutableAnnotation](../running_psalm/issues/MissingImmutableAnnotation.md): a class
  that could have `@psalm-pure`, `@psalm-immutable` or `@psalm-capabilities`;
- [MissingAbstractPureAnnotation](../running_psalm/issues/MissingAbstractPureAnnotation.md): an
  abstract method with no annotation;
- [MissingInterfaceImmutableAnnotation](../running_psalm/issues/MissingInterfaceImmutableAnnotation.md):
  an interface with no annotation.

The suggestions are off by default. Enable them in `psalm.xml`:

```xml
<psalm suggestPurityAnnotations="true">
```

The first two can be fixed automatically, with or without the flag in the config:

```bash
vendor/bin/psalm --alter --issues=MissingPureAnnotation,MissingImmutableAnnotation
```

The suggestions and
[taint analysis](../security_analysis/index.md#specializing-functions)
(on by default) both need the inferred purity of unannotated code, so it is computed when either is
on. Capability checks don't use it: a call is checked against what the callee declares, with or
without the suggestions. Only [`<capabilityRestrictions>`](#restricting-directories) follow the calls into unannotated
code.

```php
<?php
function slug(string $title): string { // inferred pure, but not declared
    return strtolower(trim($title));
}

/** @psalm-pure */
function heading(string $title): string {
    return ucfirst(slug($title)); // ImpureFunctionCall: The context is pure but function call on slug requires impure
}
```

Taint analysis can only rely on inference for functions and for methods that cannot be overridden,
so an annotation still adds precision to an overridable method, an abstract or interface method,
and a constructor.

Given this code:

```php
<?php // suggestPurityAnnotations="true"
function slug(string $title): string { // MissingPureAnnotation: slug could be marked @psalm-pure to aid security analysis, run with --alter --issues=MissingPureAnnotation to fix this
    return strtolower(trim($title));
}

final class Cart { // MissingImmutableAnnotation: Cart could be marked @psalm-capabilities read-props|write-this-props|write-refs to aid security analysis, run with --alter --issues=MissingImmutableAnnotation to fix this
    private int $items = 0;

    public function addItem(): void { // MissingPureAnnotation: addItem could be marked @psalm-capabilities read-props|write-this-props|write-refs to aid security analysis, run with --alter --issues=MissingPureAnnotation to fix this
        $this->items++;
    }

    public function count(): int {
        return $this->items;
    }
}
```

`--alter` adds `@psalm-pure` to `slug()`, and `@psalm-capabilities read-props|write-this-props|write-refs`
to `Cart` and `addItem()`. Suggestions use the four named levels only: `pure`, `read-props`,
`read-props|write-this-props|write-refs` and `impure` (`@psalm-immutable` for a class at
`read-props`). Write a narrower set by hand if you want one.

A [class-level contract](#class-level-contracts) binds every subclass too, so the one suggested
for a class is the smallest of these levels that allows:

- what the class's own methods need;
- the contract of its parent class;
- what each known subclass needs, or what its contract allows if it has one;
- for a class but not an interface, the upper bounds of its [purity templates](#defaults-and-bounds), up to which
  subclasses may bind them.

So an abstract base class whose subclasses do more, or a class with a purity template whose upper
bound is left as `impure`, gets no class-level suggestion. A subclass without an annotation is
suggested a contract on the next run, once its parent has one.

```php
<?php // suggestPurityAnnotations="true"
abstract class Shape { // fine: no suggestion, as only impure covers Circle
    /** @psalm-pure */
    public function name(): string {
        return 'shape';
    }
}

final class Circle extends Shape {
    public function draw(): void {
        echo 'o';
    }
}

class Base { // MissingImmutableAnnotation: Base could be marked @psalm-capabilities read-props|write-this-props|write-refs to aid security analysis, run with --alter --issues=MissingImmutableAnnotation to fix this
    /** @psalm-pure */
    public function name(): string {
        return 'base';
    }
}

final class Child extends Base {
    private int $count = 0;

    /** @psalm-capabilities read-props|write-this-props */
    public function increment(): void {
        $this->count++;
    }
}
```

Psalm doesn't suggest an annotation for an unannotated method that is overridden somewhere, nor
for the code calling it, since the annotation would restrict its overrides. Annotate it yourself
when you want a contract. It doesn't suggest one either when the function-like's
[parameter default values](#parameter-default-values) need capabilities the annotation wouldn't
give them. A function-like marked `@psalm-impure` is never reported.

Once enabled, these issues are reported as errors. To adopt them gradually, silence the ones you
are not ready for with `issueHandlers`:

```xml
<psalm suggestPurityAnnotations="true">
    <issueHandlers>
        <MissingAbstractPureAnnotation errorLevel="suppress" />
        <MissingInterfaceImmutableAnnotation errorLevel="suppress" />
    </issueHandlers>
</psalm>
```

## Migrating from Psalm 6

Existing annotations keep their meaning:

- `@psalm-pure` and `@psalm-immutable` are unchanged.
- `@psalm-mutation-free` means `@psalm-capabilities read-props`.
- `@psalm-external-mutation-free` means `@psalm-capabilities read-props|write-this-props|write-refs`.
  It no longer allows static properties or `static` variables: use `read-globals` or
  `write-globals` for those.

`@psalm-mutation-free` and `@psalm-external-mutation-free` are still accepted but no longer
documented or suggested. `mutation-free` and `external-mutation-free` are not capability names,
so `@psalm-capabilities mutation-free` is an `InvalidDocblock`.

What changes for your code:

- **Calls on objects of the same class are no longer free.** In Psalm 6, a method could call a
  mutating method on any object of its own class, and a `@psalm-mutation-free` method could call
  one on `$this`. Now a call on `$this` costs `write-this-props` and a call on any other object
  costs `write-props` (see [Method calls](#method-calls)).
- **Overrides are checked at every level.** Psalm 6 only reported impure overrides of
  `@psalm-external-mutation-free` methods. Now any override that needs more capabilities is
  reported, as `ImmutableDependency`.
- **`MissingImmutableAnnotation` has a new meaning.** In Psalm 6 it reported a mutable class
  inheriting from an immutable one; that is now `ImmutableDependency`. `MissingImmutableAnnotation`
  now reports a class that *could* be annotated. Review existing suppressions of it.
- **New suggestions are opt-in:** `MissingPureAnnotation`, `MissingImmutableAnnotation`,
  `MissingAbstractPureAnnotation` and `MissingInterfaceImmutableAnnotation` are only reported with
  `suggestPurityAnnotations="true"`. Run `--alter` once to adopt them (see
  [Inferring annotations](#inferring-annotations)).
- **More is checked.** Implicit calls (`__toString`, `__clone`, `__invoke`, `ArrayAccess`,
  destructors), `throw new`, `new $className` and `call_user_func` are now checked for purity.
  Builtins with side effects need specific capabilities: `io` for I/O and random numbers,
  `time` for reading the clock, `write-globals` for process-wide state such as `mt_rand()` or `ini_set()`.
- **Iteration has a purity.** `foreach` over an object costs the iterator's methods, or the
  `TPurity` of `Traversable`, `Iterator`, `Generator` and `iterable`, instead of always being
  impure (see [Iterators and generators](#iterators-and-generators)).
- **Callable types:** `pure-callable` and `pure-Closure` still work, and any capability set can
  now be written, as in `Closure[io](int): void`. The capability names (`pure`, `impure`,
  `read-props`, …) are now reserved type names.

The full list of changes is in
[UPGRADING.md](https://github.com/vimeo/psalm/blob/master/UPGRADING.md).
