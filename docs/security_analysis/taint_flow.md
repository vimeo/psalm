# Taint Flow

## The taint graph

Psalm builds a directed graph while it analyses the code: a *node* stands for a value in a place (a variable, an
argument, the result of a call), an *edge* says that the value of one node flows into the next. A *source* is a node
that starts with taints (user input), a *sink* is a node that must not receive them. Psalm reports the paths from a
source to a sink that no escape removes.

```php
<?php // --taint-analysis
function wrap(string $s): string { return $s; }

$x = wrap($_GET['a']);
echo $x;
```

`psalm --taint-analysis --dump-taint-graph=taints.dot` writes the graph; these are its edges for the example, in the order
of the flow:

```
"$_GET specialized in src/a.php:64-68" -> "$_GET['a'] from src/a.php:64-68"
"$_GET['a'] from src/a.php:64-68" -> "string-cast from src/a.php:64-73"
"string-cast from src/a.php:64-73" -> "call to wrap from src/a.php:64-73"
"call to wrap from src/a.php:64-73" -> "wrap#1 specialized in src/a.php:59"
"wrap#1" -> "$s from src/a.php:27-28"
"$s from src/a.php:27-28" -> "wrap"
"wrap specialized in src/a.php:59" -> "$x from src/a.php:54-55"
"$x from src/a.php:54-55" -> "$GLOBALS['x']" -> "call to echo from src/a.php:82-83"
"call to echo from src/a.php:82-83" -> "echo#1 specialized in src/a.php:77"
```

+ `wrap#1` is the node of the first argument of `wrap()` and `wrap` the node of its result: the nodes of the function
  itself. Unless the function is specialized, they are shared by all its calls, so what one caller passes in comes out
  at every other caller.
+ *Specialized* nodes (`wrap#1 specialized in …`) belong to one call only. For a function that is
  [specialized](index.md#specializing-functions), or that Psalm infers to be pure, the
  taints go from the arguments of a call to its result without leaving that call, which is why the flow above ends in
  `$x` and not in the other callers of `wrap()`.

To add edges that the code doesn't show, use the annotations of the next section, or the methods described in
[Taint flows from plugins](#taint-flows-from-plugins).

## Optimized Taint Flow

When dealing with frameworks, keeping track of the data flow might involve different layers
and even other 3rd party components. Using the `@psalm-flow` annotation allows PsalmPHP to
take a shortcut and to make a tainted data flow more explicit.

### Proxy hint

```php
<?php // --taint-analysis
/**
 * @psalm-flow proxy exec($value)
 */
function process(string $value): void {}

process($_GET['malicious'] ?? '');
```

The example above states, that the function `process($value)` is a proxy of the native PHP
function `exec($value)` - which is potentially vulnerable to code execution (`TaintedShell`).

**Examples**

+ `@psalm-flow proxy exec($value)` referencing the global/scoped function `exec`
+ `@psalm-flow proxy MyClass::mySinkMethod($value)` referencing a function/method of the class `MyClass`

### Return value hint

```php
<?php // --taint-analysis
/**
 * @psalm-flow ($value, $items) -> return
 */
function inputOutputHandler(string $value, string ...$items): string
{
    // lots of complicated magic
}

echo inputOutputHandler('first', 'second', $_GET['malicious'] ?? '');
```

The example above states, that the function parameters `$value` and `$items` are reflected
again in the return value. Thus, in case any of the input parameters to the function
`inputOutputHandler` is tainted, then the resulting return value is as well. In this
example `TaintedHtml` would be detected due to using `echo`.

### Object to return value hint

```php
<?php // --taint-analysis
interface Message
{
    /**
     * @psalm-taint-specialize
     * @psalm-flow ($this) -> return
     */
    public function getBody(): string;
}

/**
 * @psalm-taint-source input
 */
function fetch(): Message {
    // a request to another server
}

echo fetch()->getBody();
```

`$this` in a return value hint states that what a method returns holds what the object it is called on holds: here,
the bodies of the messages `fetch()` returns are tainted, while those of the messages the code builds itself only hold
what they were given. This is useful for methods whose bodies Psalm doesn't analyze, such as those of interfaces,
stubs and vendor code. With `@psalm-taint-specialize`, each call returns what its own object holds; without it, what
any object the method is called on holds flows into what every call returns.

The methods of the builtin containers and iterators (`ArrayObject`, `ArrayIterator`, `SplObjectStorage`, …) and of
`Generator` return what their object holds without annotations: `getArrayCopy()` all of it, `offsetGet('key')` what is
stored under `'key'`, `current()` an element, `key()` a key, and `Generator::getReturn()` what the generator returns. A
`foreach` over an `IteratorAggregate` gives the keys and values of the iterator its `getIterator()` returns, as a call
of `getIterator()` would (with its sources and flows). Plugins that follow calls themselves (such as the method calls of
a template) get the path along which a method returns what its object holds with `Codebase::getReceiverTaintPath()`:
`=`, `arrayvalue-fetch`, `arrayvalue-fetch-'key'` given the types of the arguments of a call with a literal key,
`arraykey-fetch` or `return`, or null for a method returning none of it.

### Callable result to return value hint

```php
<?php // --taint-analysis
interface Cache
{
    /**
     * @template T
     * @param callable(): T $compute
     * @return T
     * @psalm-taint-specialize
     * @psalm-flow ($compute()) -> return
     */
    public function get(string $key, callable $compute): mixed;
}

function show(Cache $cache): void
{
    echo $cache->get('key', fn(): string => $_GET['malicious'] ?? '');
}
```

`$compute()` in a return value hint states that what the function returns holds what the callables given to `$compute`
return: the closure's body, or the function named. Here `TaintedHtml` is detected. As for `$this`, each call returns
what its own callables return only with `@psalm-taint-specialize`.

### Arguments to callables

```php
<?php // --taint-analysis
interface Events
{
    /**
     * @param callable(string): void $listener
     * @psalm-taint-specialize
     * @psalm-flow ($payload) -> $listener()
     */
    public function dispatch(string $payload, callable $listener): void;
}

function listen(Events $events): void
{
    $events->dispatch((string) ($_GET['x'] ?? ''), function (string $payload): void {
        echo $payload; // TaintedHtml
    });
    $events->dispatch('safe', function (string $payload): void {
        echo $payload; // no issue
    });
}
```

`-> $listener()` states that the callables given to `$listener` are called with what is given to `$payload`, as their
arguments. A callable as a source gives them what the callables return, as `array_reduce()` gives its callback the
carry its previous call returned:

```php
<?php // --taint-analysis
interface Retry
{
    /**
     * @param callable(string): string $attempt
     * @psalm-taint-specialize
     * @psalm-flow ($attempt()) -> $attempt()
     */
    public function run(callable $attempt): void;
}

function retry(Retry $retry): void
{
    $retry->run(function (string $previous): string {
        echo $previous; // TaintedHtml
        return (string) ($_GET['x'] ?? '');
    });
}
```

`$this` gives them the object the method is called on, and a keyed store (see below) what it holds:

```php
<?php // --taint-analysis
final class Events
{
    public function __construct(public string $payload) {}

    /** @psalm-flow ($this) -> $callback() */
    public function dispatch(callable $callback): void {}
}

final class Bus
{
    /** @psalm-flow ($message) -> Bus::$queue[*] */
    public static function send(string $message): void {}

    /** @psalm-flow Bus::$queue[*] -> $handler() */
    public static function consume(callable $handler): void {}
}

(new Events((string) $_GET['a']))->dispatch(static function (Events $events): void {
    echo $events->payload; // TaintedHtml
});

Bus::send((string) $_GET['a']);
Bus::consume(static function (string $message): void {
    echo $message; // TaintedHtml
});
```

### Keyed stores

Caches, key-value stores and similar services keep what they are given out of the analyzed code, under a key. Their
methods can say so, and what is stored under a key then flows into what the reads of that key return, wherever the
code reading it is:

```php
<?php // --taint-analysis
final class Cache
{
    /**
     * @psalm-flow ($value) -> Cache::$data[$key]
     */
    public static function set(string $key, string $value): void {}

    /**
     * @psalm-flow Cache::$data[$key] -> return
     */
    public static function get(string $key): string {}
}

function remember(string $id): void {
    Cache::set('comment_' . $id, $_GET['comment'] ?? '');
}

echo Cache::get('comment_1'); // TaintedHtml
echo Cache::get('title_1');   // no issue
```

+ `($value, $other) -> Store::$data[$key]` stores the arguments given to `$value` and `$other` under the key given to
  `$key`, and `Store::$data[$key] -> return` makes a call return what is stored under its key. `($compute())` stores
  what the callables given to `$compute` return, as in a [return value hint](#callable-result-to-return-value-hint):
  `($compute()) -> Cache::$data[$key]` for a cache computing what it stores when the key is missing.
+ A store is named like a static property, `Class::$name`. The class and the property need not exist; `self` names
  the class declaring the method. The methods of other classes (a wrapper, an extension) share a store by naming the
  same one.
+ `static` names the class the method is called on, giving each class its own store, e.g. for the temporary
  properties of ORM models: `($value) -> static::$temp[$key]`. What is stored through a class can be read through it,
  its subclasses and their parents and interfaces, but not through unrelated classes.
+ `[*]` is any key: `($values) -> Store::$data[*]` for a method storing an array of keys and values, and
  `Store::$data[*] -> return` for one returning what is stored under any key. `[$keys[*]]` is each key of a list, as
  for `mGet(array $keys)`, or each argument of a variadic parameter, as for `mGet(string ...$keys)`. In nested stores,
  like `Store::$data[$namespace][$key]`, only the first key tells the values apart.
+ Keys are told apart by what the analysis knows of them. Literal strings, integers and class names give exact keys.
  An integer and its decimal string, like `7` and `'7'`, give the same key. Otherwise the analysis uses what it knows
  of the key's start: the start of a concatenation, of an interpolated string, of a `sprintf()` format up to its first
  conversion other than `%s`, of an `implode()` of a list with a literal separator, `__CLASS__`, or what the variable
  (also one a closure uses), the property of `$this`, the method of the class or the function giving the key starts
  with (what all the returns of one ending in a `return` start with). A property set only by its default and its
  constructor starts like what the constructor is given by the `new` of the classes analyzed. In these, what is
  written in a method (not in a closure declared in it) knows `__NAMESPACE__`, and `__CLASS__`, `__FUNCTION__` and
  `__METHOD__` outside a trait or an anonymous class. The keys of a list start like all its items: those of a literal
  list, those assigned to it (`$keys[] = 'lock_' . $id;`), and those of a list a method or a function builds this way
  and returns. A key the analysis knows nothing of can be any key.
+ Psalm's stubs declare the keyed store of phpredis, `Redis::$data`, and that of APCu, `APCu::$data`. Plugins can
  connect their own nodes to a store with `Codebase::addTaintStoreWrite()` (paths from a node into the store under
  the names) and `Codebase::addTaintStoreRead()` (paths from the store to a node), with the names
  `Codebase::getTaintStoreNames()` tells for an expression, for stores whose keys an annotation can't express (a
  table named in an SQL query).

### Databases

A value stored in the database comes back out of it: what a query stores in a column of a table taints what the
queries selecting that column read, wherever they are. Psalm reads the SQL of the queries run with `PDO`, `mysqli`,
`pgsql` and `SQLite3`:

- an `INSERT`, `REPLACE` or `UPDATE` stores in each column the value of its placeholder, or the part of the SQL the
  analysis doesn't know the text of (a variable concatenated into it);
- a `SELECT` reads each column it names into the key of that name of the rows fetched. `SELECT *` reads each
  column of the table under its name, and any of them by position, as the order of the columns isn't known.

```php
<?php // --taint-analysis
function store(PDO $pdo): void {
    $statement = $pdo->prepare('INSERT INTO comments (author, body) VALUES (?, ?)');
    $statement->execute(['admin', $_GET['body'] ?? '']);
}

function show(PDO $pdo): void {
    $row = $pdo->query('SELECT author, body FROM comments')->fetch();
    echo (string) $row['body'];   // TaintedHtml
    echo (string) $row['author']; // no issue
    echo (string) $pdo->query('SELECT name FROM users')->fetchColumn(); // no issue

    $row = $pdo->query('SELECT * FROM comments')->fetch();
    echo (string) $row['body'];   // TaintedHtml
    echo (string) $row['author']; // no issue
    echo (string) $row[0];        // TaintedHtml
}
```

Where the analysis can't tell the table or the column, the query stores in, or reads from, every column it can be:

```php
<?php // --taint-analysis
function store(PDO $pdo): void {
    $pdo->prepare('INSERT INTO comments (author, body) VALUES (?, ?)')->execute(['admin', $_GET['body'] ?? '']);
}

function show(PDO $pdo, string $table): void {
    echo (string) $pdo->query("SELECT name FROM $table LIMIT 1")->fetchColumn(); // TaintedHtml
    echo (string) $pdo->query("SELECT * FROM $table LIMIT 1")->fetch()['body'];  // TaintedHtml
    echo (string) $pdo->query("SELECT * FROM $table LIMIT 1")->fetch()['name'];  // no issue
}
```

- A query it can't parse, a table name that isn't a literal and `INSERT INTO t VALUES (...)` without the column
  list read or write any column. A table name that isn't a literal can be any table.
- A column a `UNION` of `SELECT *` gives can be any column of their tables.
- The values given to a prepared statement it can't follow back to the query that prepared it (a statement passed
  to another function) are stored in every column of every table.

Psalm reads a part of the SQL it doesn't know the text of as a value when known SQL follows it, or when it is a number:

```php
<?php // --taint-analysis
function store(PDO $pdo, int $id): void {
    $bio = $pdo->quote($_GET['bio'] ?? '');
    $pdo->exec("INSERT INTO users (bio) FORMAT JSONEachRow $bio");  // ClickHouse
    $pdo->exec("ALTER TABLE users UPDATE bio = $bio WHERE id = 1"); // ClickHouse
    $pdo->exec("UPDATE users SET bio = $bio WHERE id = 1");
    $pdo->exec(sprintf('UPDATE users SET bio = %s WHERE id = %d', $bio, $id));
    $pdo->exec("UPDATE users SET bio = $bio WHERE id = $id");
    $sql = "UPDATE users SET bio = $bio";
    $pdo->exec("$sql WHERE id = 1");
}

function show(PDO $pdo): void {
    echo (string) $pdo->query('SELECT bio FROM users')->fetchColumn();  // TaintedHtml
    echo (string) $pdo->query('SELECT name FROM users')->fetchColumn(); // no issue
}
```

A statement that ends with such a part can't be parsed, because the part can go on with it (`'', name = '...'`,
`ON DUPLICATE KEY UPDATE ...`, another statement). Neither can a statement with such a part in a comment:

```php
<?php // --taint-analysis
function store(PDO $pdo): void {
    $bio = $pdo->quote($_GET['bio'] ?? '');
    $pdo->exec("UPDATE users SET bio = $bio");                           // can't be parsed
    $pdo->exec(sprintf('UPDATE users SET bio = %s', $bio));              // can't be parsed
    $pdo->exec("UPDATE users SET bio = 'none' /* $bio */ WHERE id = 1"); // can't be parsed
    $sql = "UPDATE users SET bio = $bio";
    $pdo->exec($sql);                                                    // can't be parsed
}

function show(PDO $pdo): void {
    echo (string) $pdo->query('SELECT name FROM users')->fetchColumn(); // TaintedHtml
}
```

#### Your own database layer

Inside a method that runs the queries it is given, Psalm doesn't know their SQL, and what a method stores through code
Psalm doesn't analyze is lost. [Annotations](annotations.md#database-annotations) describe the queries such methods
run: Psalm then reads the SQL at each call, and ignores the queries in their bodies:

```php
<?php // --taint-analysis
final class Db
{
    public function __construct(private PDO $pdo) {}

    /**
     * @psalm-database-query $sql $params rows
     */
    public function all(string $sql, array $params = []): array {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll();
    }

    /**
     * @psalm-database-insert $table $data
     */
    public function insert(string $table, array $data): void {
        // runs the query with a library Psalm doesn't analyze
    }
}

function run(Db $db): void {
    $db->insert('users', ['name' => 'admin', 'bio' => $_GET['bio'] ?? '']);
    foreach ($db->all('SELECT name, bio FROM users') as $user) {
        echo (string) $user['bio'];  // TaintedHtml
        echo (string) $user['name']; // no issue
    }
}
```

### Properties set and got by name

ORM models and other property bags often set and get properties by name. These annotations tell Psalm which property
a method sets or returns:

```php
<?php // --taint-analysis
/**
 * @property string $title
 * @property string $body
 */
abstract class Model
{
    abstract public function __get(string $name): mixed;

    /** @psalm-flow ($value) -> $this->$name */
    abstract public function set(string $name, string $value): void;

    /** @psalm-flow $this->$name -> return */
    abstract public function get(string $name): string;
}

function save(Model $model): void {
    $model->set('title', $_GET['title'] ?? '');
}

function show(Model $model): void {
    echo $model->title;       // TaintedHtml
    echo $model->get('title'); // TaintedHtml
    echo $model->get('body');  // no issue
}
```

+ `($value) -> $this->$name` sets the property named by `$name` to `$value`, like `$object->title = $value`.
+ `$this->$name -> return` returns that property, like `$object->title`.
+ `$this->*` is any property: `($values) -> $this->*` for a method like `setProperties()`, `$this->* -> return` for
  one like `toArray()`.
+ `($values) -> $this->{key}` sets each property to what is under its name in the array `$values`, and
  `$this->{key} -> return[key]` returns an array holding each property under its name. Unlike `$this->*`, they keep
  the properties apart:

  ```php
  /** @psalm-flow ($values) -> $this->{key} */
  abstract public function setProperties(array $values): void;

  /** @psalm-flow $this->{key} -> return[key] */
  abstract public function toArray(): array;
  ```

  After `$model->setProperties(['title' => $_GET['title'], 'body' => 'text'])`, only `$model->title` and
  `$model->toArray()['title']` are tainted. What is under a key the analysis doesn't know (an array whose keys aren't
  literals, or a key read with a variable) may be any property, and a key that names no property of the class is
  still returned under that key.
+ When `$name` isn't a literal string, the call sets or returns every property it may name, also a declared one: for
  methods setting and getting the elements of an array property, use the flows of
  [properties held in an array property](#properties-held-in-an-array-property). A copy loop,
  `foreach ($values as $name => $value) { $model->set($name, $value); }`, sets each property to what is under its
  name in `$values`, as `($values) -> $this->{key}` does, when `$name` and `$value` are still the key and the value of
  the loop.
+ An override that passes its parameters on to a method of the same flow, `parent::set($name, $value)` or
  `$this->set($name, $value)`, would set every property there, its `$name` not being a literal. When the override
  declares the same flow, and the methods it overrides declare it too, the call gets no flow of its own: each call of
  the override sets the property of the name it is given, by its own flow. The same goes for a read,
  `return parent::get($name);`, when the call is what the override returns:

  ```php
  final class Post extends Model
  {
      /** @psalm-flow ($value) -> $this->$name */
      #[Override]
      public function set(string $name, string $value): void {
          if ($name === '') {
              return;
          }
          parent::set($name, $value);
      }
  }
  ```

  After `$post->set('title', $_GET['title'])`, only `$post->get('title')` is tainted. A parameter reassigned or
  changed before the call (`parent::set(strtolower($name), $value)`), given to another parameter, or a read used
  otherwise than returned keeps the flows of the call, as do the objects of a class with `@psalm-taint-specialize`.
  A call through a closure or a callable (`$post->set(...)`, `Closure::fromCallable([$post, 'set'])`) applies no
  flow: once the code calls the override, or a method it overrides, that way anywhere, the call in its body sets and
  gets every property again.
+ For a class with [`@psalm-taint-specialize`](index.md#specializing-classes), properties
  are tracked per object.
+ `return->` in place of `$this->` sets the properties of the copy of the object that the method returns, as the
  `with...()` methods of an immutable object do. The copy holds what the object holds, with those properties set:

  ```php
  /** @psalm-flow ($value) -> return->properties[$name] */
  public function with(string $name, mixed $value): static {
      $copy = clone $this;
      $copy->properties[$name] = $value;
      return $copy;
  }
  ```

  After `$query = $query->with('city', $_GET['city'])->with('page', '1')`, only the `city` of `$query` is tainted.
  The flows add to what the body of the method returns, they don't replace it. Only the body's write that a flow
  describes, `$copy->properties[$name] = $value` here, gets no path of its own: its key isn't a literal in the body, so
  the value would be set under any key, while each call sets it under the key it is given. That is the case when the
  write is of the parameters the flow names, as given to the method, into a variable that holds `clone $this` and is
  only written to and returned. Every other flow of the body is kept, so a flow that misses some of what the body does
  hides none of it. A method sets either the properties of `$this` or those of the copy it returns.

### Properties held in an array property

Models often hold their properties in an array property under their names, and their methods read and write them
there. `@psalm-taint-property-bag` on the class names that array property: an element of it is the property of that
name, in the methods of the class and of the classes extending it, and in the flows of the methods setting and getting
properties by name.

```php
<?php // --taint-analysis
/** @psalm-taint-property-bag $properties */
abstract class Model
{
    /** @var array<string, mixed> */
    protected array $properties = [];

    /** @psalm-flow $this->properties[$name] -> return */
    public function __get(string $name): mixed {
        return $this->properties[$name] ?? null;
    }

    /** @psalm-flow ($value) -> $this->properties[$name] */
    abstract public function set(string $name, mixed $value): void;

    /** @psalm-flow $this->properties -> return */
    abstract public function toArray(): array;
}

/**
 * @property string $title
 * @property string $body
 */
abstract class Article extends Model
{
    public int $id = 0;

    public function setTitle(string $title): void {
        $this->properties['title'] = $title;
    }

    public function getBody(): string {
        return (string) $this->properties['body'];
    }
}

function save(Article $article): void {
    $article->setTitle($_GET['title'] ?? '');
    $article->set('title', $_GET['title'] ?? '');
}

function show(Article $article): void {
    echo $article->title;              // TaintedHtml
    echo $article->toArray()['title']; // TaintedHtml
    echo $article->getBody();          // no issue
    echo $article->id;                 // no issue
}
```

+ `$this->properties['title']` reads `$this->title`, and `$this->properties['title'] = $value` sets it, also under
  further keys (`$this->properties['tags']['main'] = $tag`). They meet `$object->title`, `@property` tags and the
  flows of [properties set and got by name](#properties-set-and-got-by-name).
+ `($value) -> $this->properties[$name]` sets the property named by `$name`, and `$this->properties[$name] -> return`
  returns it: those of `@property` tags and those without a tag when `$name` isn't a literal string, but never a
  declared property, unlike `$this->$name`. `$this->properties[*]` is any of them. `($values) -> $this->properties`
  and `$this->properties -> return` set and return each of them under its name, like `$this->{key}`. These flows also
  apply to the parent classes, interfaces and subclasses of the class, and the rules of
  [a property and its elements](#a-property-and-its-elements) apply too.
+ In the bodies of the methods, an element under a key that isn't a literal, and the whole array, are only the array
  property: declare the flows of the methods setting and getting properties by name with `@psalm-flow`.

### Property bags of a type

The type of the property bag gives the properties it holds their types: with
`@var array{id: int|string|null, ...<string, mixed>}`, the property `id` can't carry what only an array or an object
can, as when [validating the type](index.md#validate-the-type). This applies to what flows into it, through any write
or flow (`($values) -> $this->properties`, `($value) -> $this->properties[$name]`, `$this->properties['id'] = $value`,
an assignment of `$object->id`...), and to what a flow reading it by name returns (`$this->properties[$name] -> return`
for `get('id')`). The other properties keep their taints, and so does `id` for the taints its type can carry: a string
still carries HTML. The type of the element under a key the shape doesn't name, `mixed` here, removes nothing.

```php
<?php // --taint-analysis
/** @psalm-taint-property-bag $properties */
abstract class Model
{
    /** @var array{id?: int|string|null, ...<string, mixed>} */
    private array $properties = [];

    /** @psalm-flow ($values) -> $this->properties */
    public function setProperties(array $values): void {
        foreach ($values as $name => $value) {
            $this->set((string) $name, $value);
        }
    }

    /** @psalm-flow ($value) -> $this->properties[$name] */
    public function set(string $name, mixed $value): void {
        if ($name === 'id') {
            if ($value !== null && !is_int($value) && !is_string($value)) {
                throw new InvalidArgumentException('An id must be an int, a string or null');
            }
            $this->properties['id'] = $value;
            return;
        }
        $this->properties[$name] = $value;
    }

    /** @psalm-flow $this->properties[$name] -> return */
    abstract public function get(string $name): mixed;
}

/** @psalm-taint-sink nosql $filter */
function find(array $filter): void {}

function update(Model $model): void {
    $model->setProperties((array) json_decode($_GET['model'] ?? '', true));
    find(['id' => $model->get('id')]);     // no issue: an int or a string is no query
    find(['name' => $model->get('name')]); // TaintedNosql
}
```

The analysis takes the type as declared: check the values where every write passes, as `set()` does here. An array
the flows return whole (`$this->properties -> return`) still holds what any property may hold under each key, and so
does what a method body reads from the array under a key that isn't a literal (`return $this->properties[$name];`).

### A property and its elements

A method can also say which property it sets or returns by naming it, and which element of an array property by the
parameter giving its key, for request objects and other containers holding their values in an array property:

```php
<?php // --taint-analysis
abstract class Request
{
    /** @var array<string, string> */
    protected array $vars = [];

    /** @psalm-flow ($vars) -> $this->vars */
    abstract public function __construct(array $vars);

    /** @psalm-flow ($value) -> $this->vars[$name] */
    abstract public function set(string $name, string $value): void;

    /** @psalm-flow $this->vars[$name] -> return */
    abstract public function get(string $name): string;

    /** @psalm-flow $this->vars -> return */
    abstract public function toArray(): array;
}

function save(Request $request): void {
    $request->set('title', $_GET['title'] ?? '');
}

function show(Request $request): void {
    echo $request->get('title');            // TaintedHtml
    echo $request->get('body');             // no issue
    echo $request->toArray()['title'];      // TaintedHtml
}
```

+ `($value) -> $this->vars` sets the property `vars`, like `$object->vars = $value`, and `$this->vars -> return`
  returns it. The arrays set keep their keys.
+ `($value) -> $this->vars[$name]` sets the element of `vars` under the key given to `$name`, like
  `$object->vars[$name] = $value`, and `$this->vars[$name] -> return` returns it. Keys are told apart as for
  [keyed stores](#keyed-stores). When the array property holds the properties of the object under their names, see
  [properties held in an array property](#properties-held-in-an-array-property).
+ `$this->vars[*]` is any element: `($value) -> $this->vars[*]` for a method like `add()`, `$this->vars[*] -> return`
  for one returning any of them.
+ The flows into the properties of a constructor set them on the object it constructs: `new Request(['title' =>
  $_GET['title']])` taints `get('title')` of the requests. They also apply to `($values) -> $this->$name`,
  `($values) -> $this->*` and `($values) -> $this->{key}`.

### Combined proxy & return value hint

```php
<?php // --taint-analysis
/**
 * @psalm-flow proxy exec($value)
 * @psalm-flow ($value, $items) -> return
 */
function handleInput(string $value, string ...$items): string
{
    // lots of complicated magic
}

echo handleInput($_GET['malicious'] ?? '');
```

The example above combines both previous examples and shows, that the `@psalm-flow` annotation
can be used multiple times. Here, it would lead to detecting both `TaintedHtml` and `TaintedShell`.

## Taint flows from plugins

Plugins can add flows that annotations can't express with these `Codebase` methods (`$source` is the event's
`getStatementsSource()`):

+ `getTaintNode($source, $label, $location, $value_type = null)`: a node for a value at a location. The taints of
  `$value_type` flow into it. To make an expression carry what reaches the node, use
  `$type->addParentNodes([$node])`.
+ `getTaintPropertyNode('Class::$name')`: the node holding a property's value. The property doesn't need to be declared.
+ `addTaintSink($taint_id, $location, $taints, $message)`: adds a sink and returns it. Sinks with one id for the same
  expression combine their taints. With a `$message`, the issues for the flows of `$taints` into the sink have that
  message instead of the usual one of their type. Their CWE ids stay those of the issue type:

  ```php
  $codebase->addTaintSink('my-plugin:raw', $location, TaintKind::INPUT_HTML, 'Template::raw() prints its value unescaped: use Template::text()');
  // TaintedHtml: Template::raw() prints its value unescaped: use Template::text() (CWE-79)
  ```
+ `addTaintPath($source, $from, $to, $path_type = '=', $added_taints = 0, $removed_taints = 0)`: connects two nodes.
+ `addTaintPropertyAssignment($source, $value, 'Class::$name')`: assigns the node `$value` to an instance property
  of an object of the class, as `$object->name = ` does: what the parent classes sharing the property and the
  subclasses read of it gets the value too.
+ `getTaintReturnNode($source, $function, $call_location = null)`, `getTaintArgumentNode($source, $function, $offset,
  $call_location = null)` and `getTaintReceiverNode($source, 'Class::method', $call_location)`: the nodes of what a
  function (`'ns\f'`), a method (`'Class::method'`) or a closure (its `Closure`/`ArrowFunction` node) returns, of its
  parameter at `$offset` and of the object it runs on, for a call the code doesn't show (e.g. a framework's). Given
  the location of the call, these are the nodes of that call if Psalm tells its calls apart (see
  `@psalm-taint-specialize`); the receiver node only exists then (null otherwise).
+ `addTaintDatabaseWrite($source, $node, $table, $column)` and `addTaintDatabaseRead($source, $table, $column, $node)`:
  paths from a node into a column of a table of the [database](#databases), and from the column to a node, for
  values the code stores and reads in ways the queries don't show (the fields of ORM models stored in the columns of
  their table). A null table or column is any.
+ `addTaintValidation($source, $call, $value, $removed_taints, $kind)`: records that the call `$call` validates
  `$value` (a local variable, or one cast to a string) against a pattern removing `$removed_taints`
  (`getTaintsRemovedByPattern($pattern)`). Where a condition on its result tells the validation passed, the variable
  can't carry those taints, as long as it holds the same value: `$validator->fails()` and `passes()` for a result of
  kind `validator`, `count($violations) > 0`, `$violations->count() === 0`, ... for one of kind `violations`. Call it
  from `afterExpressionAnalysis()`.
+ `addTaintedCall($function, $argument_nodes, $argument_types, $call_location, $source = null)`: wires a call of a
  function or a method from the nodes and the types of its arguments, as Psalm wires a PHP call of it (sinks,
  conditional sinks and escapes, flows, specialization), and returns the node of what it returns. See
  [Wiring calls into the taint graph](../running_psalm/plugins/authoring_plugins.md#wiring-calls-into-the-taint-graph).
+ `tracksTaintFlow($source)`: false when taints aren't tracked there, e.g. when `TaintedInput` is suppressed. The
  methods above then add nothing.

See [examples/plugins/TaintModelFields.php](https://github.com/vimeo/psalm/blob/master/examples/plugins/TaintModelFields.php),
which tracks ORM model fields from `set()` to `get()`,
[examples/plugins/TaintModelTables.php](https://github.com/vimeo/psalm/blob/master/examples/plugins/TaintModelTables.php),
which stores the fields of models in the columns of their table, and
[examples/plugins/TaintPageComponents.php](https://github.com/vimeo/psalm/blob/master/examples/plugins/TaintPageComponents.php),
which outputs what the components of a page render, as a framework would.
