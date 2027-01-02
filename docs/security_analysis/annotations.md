# Security analysis annotations

## `@psalm-taint-source <taint-type #conditional> [return['key']]`

See [Custom taint sources](custom_taint_sources.md#taint-source-annotation),
[Conditional sources](custom_taint_sources.md#conditional-sources) and
[Class constants](custom_taint_sources.md#class-constants).

## `@psalm-taint-source <taint-type>` on a property

Each read of the property is a source. A property takes neither a conditional taint type nor `return['key']`. See
[Properties](custom_taint_sources.md#properties).

## `@psalm-taint-source <taint-type> $<param-name>`

In the docblock of a function or method, or inline before a parameter without `$<param-name>`: what the body gets in
the parameter is a source. See [Parameters](custom_taint_sources.md#parameters). Older versions of Psalm ignored
`$<param-name>` and made what the function returns a source: remove `$<param-name>` to keep that.

```php
<?php // --taint-analysis

/** @psalm-taint-source input $query */
function search(string $query): void {
    echo $query; // TaintedHtml
}
```

## `@psalm-taint-source none`

An override that isn't a source of what the method it overrides is a source of. See
[Custom taint sources](custom_taint_sources.md#taint-source-annotation). On a property, a redeclaration that isn't a
source of what the property it redeclares or implements is a source of. See
[Properties](custom_taint_sources.md#properties).

## `@psalm-taint-sink <taint-type #conditional> <param-name>`

See [Custom taint sinks](custom_taint_sinks.md) and [Conditional sinks](custom_taint_sinks.md#conditional-sinks).

## `@psalm-taint-escape <taint-type #conditional>`

See [Your own escaping functions](index.md#your-own-escaping-functions).

## `@psalm-taint-unescape <taint-type>`

See [What Psalm can't see](index.md#what-psalm-cant-see).

## `@psalm-assert-untainted [<taint-type>] $<param-name>`, `@psalm-assert-untainted-if-true <taint-type> $<param-name>` and `@psalm-assert-untainted-if-false <taint-type> $<param-name>`

A validation function can say that its argument can't hold the taints of `<taint-type>` (any taint without it) once
the call returns (`@psalm-assert-untainted`), or where it returns true (`-if-true`) or false (`-if-false`):

```php
<?php // --taint-analysis

/**
 * @psalm-assert-untainted $id
 */
function assertValidId(string $id): void {
    if (!ctype_digit($id)) {
        throw new InvalidArgumentException('Invalid id');
    }
}

/**
 * @psalm-assert-untainted sql $name
 */
function assertNoQuotes(string $name): void {
    if (str_contains($name, "'")) {
        throw new InvalidArgumentException('Quotes are not allowed');
    }
}

/**
 * @psalm-assert-untainted-if-true sql $id
 */
function isValidId(string $id): bool {
    return ctype_digit($id);
}

function delete(PDO $pdo): void {
    $id = (string) $_GET['id'];

    if (!isValidId($id)) {
        $pdo->exec('DELETE FROM events WHERE id = ' . $id); // TaintedSql
        return;
    }

    $pdo->exec('DELETE FROM events WHERE id = ' . $id); // safe
    echo $id; // TaintedHtml

    $other = (string) $_GET['other'];
    assertValidId($other);
    echo $other; // safe

    $name = (string) $_GET['name'];
    assertNoQuotes($name);
    $pdo->exec("DELETE FROM users WHERE name = '" . $name . "'"); // safe
    echo $name; // TaintedHtml
}
```

## Taint type complements

You can write `~(<taint-type>|<taint-type>)` (or `~<taint-type>` for one) for any `<taint-type>` in these annotations
to match every taint except the ones you list. It matches built-in taints (`user_secret`, `system_secret` and
`secret_key` too) and custom taints, even if another annotation registers them later, but never `hardcoded_secret`
(see [TaintedHardcodedSecret](../running_psalm/issues/TaintedHardcodedSecret.md)): a value written in the code isn't
something coming in or going out. It doesn't match `pii` either, except in `@psalm-taint-escape`: only an annotation
naming personal data gives it or is a sink of it (see [TaintedPii](../running_psalm/issues/TaintedPii.md)), and an
escape of every taint but a few, like the `~secret_key` of hashes, removes it. You can list aliases, like `input`.
Write it without spaces.

```php
<?php // --taint-analysis

/**
 * Taken from the request line, which can't hold a line break: any input but a header injection
 *
 * @psalm-taint-source ~(header|user_secret|system_secret|secret_key)
 */
function getRequestPath(): string {}
```

The taints the native types of a value can't hold are still removed from it: a `string` returned by
`getRequestPath()` above can't be a NoSQL query.

## `@psalm-cli-only`

See [Command-line code](index.md#command-line-code).

## `@psalm-cli-only-instances`

On a final class: its instances only exist in command-line processes, so the code that requires one only runs from the
command line. See [Classes only instantiated from the command line](index.md#classes-only-instantiated-from-the-command-line).

## `@psalm-taint-property-bag $<property>`

On a class: the array property `$<property>` holds the properties of its objects under their names.
See [Properties held in an array property](taint_flow.md#properties-held-in-an-array-property)

## `@psalm-taint-specialize`

See [Specializing functions](index.md#specializing-functions) and [Specializing classes](index.md#specializing-classes).

## `@psalm-flow [proxy <function-like>] ( <arg>, [ <arg>, ] ) [ -> return ]`

See [Taint Flow](taint_flow.md#optimized-taint-flow).

Each `<arg>` is a parameter, like `$value`. With `-> return`, an `<arg>` can also be:

- `$this`: the object the method is called on
- a parameter followed by `()`, like `$compute()`: what the callables passed to that parameter return

## `@psalm-flow ( <arg>, [ <arg>, ] ) -> $<callable>()`

The callables given to the parameter `$<callable>` are called with what is given to the `<arg>`s. See
[Arguments to callables](taint_flow.md#arguments-to-callables).

## `@psalm-flow ( <arg>, [ <arg>, ] ) -> <Class>::$<store>[<key>]` and `@psalm-flow <Class>::$<store>[<key>] -> return`

See [Keyed stores](taint_flow.md#keyed-stores)

## Database annotations

For security analysis: these annotations say which queries the methods of a database layer run (your own wrapper,
a library's connection class), so that what one query stores in a column taints what the queries reading that column
return. Psalm reads the SQL at each call and ignores the queries the annotated method's body runs. See
[Databases](taint_flow.md#databases).

### `@psalm-database-query $sql [$params] [result] [readonly]`

The method runs the SQL given to `$sql`, with the values of its placeholders given to `$params`: a list for `?`, an
array keyed by name for `:name` and `{name:Type}`.

```php
<?php // --taint-analysis
final class Db
{
    /**
     * @psalm-database-query $sql $params none
     */
    public function execute(string $sql, array $params = []): void {}

    /**
     * @psalm-database-query $sql $params rows
     */
    public function all(string $sql, array $params = []): array {}

    /**
     * @psalm-database-query $sql $params value
     */
    public function value(string $sql, array $params = []): mixed {}
}

function run(Db $db): void {
    $db->execute('INSERT INTO users (name, bio) VALUES (?, ?)', ['admin', $_GET['bio'] ?? '']);

    foreach ($db->all('SELECT name, bio FROM users') as $user) {
        echo (string) $user['bio'];  // TaintedHtml
        echo (string) $user['name']; // no issue
    }

    echo (string) $db->value('SELECT bio FROM users WHERE id = ?', [1]);  // TaintedHtml
    echo (string) $db->value('SELECT name FROM users WHERE id = ?', [1]); // no issue
}
```

The last word says what the method returns of the rows the query selects:

| `result`           | The method returns                                                  | Like                          |
|--------------------|---------------------------------------------------------------------|-------------------------------|
| `result` (default) | a result to fetch the rows from with `@psalm-database-fetch`, or a row | `PDO::query()`             |
| `rows`             | a list of rows                                                      | `PDOStatement::fetchAll()`    |
| `value`            | the first column of the first row                                   | `PDOStatement::fetchColumn()` |
| `column`           | a list of the first column of each row                              | `fetchAll(PDO::FETCH_COLUMN)` |
| `none`             | nothing read from the database                                      | `PDO::exec()`                 |

With `readonly`, the method runs only queries that read, like ClickHouse with its `readonly` setting: a query Psalm
can't parse reads any column, but stores nothing.

```php
<?php // --taint-analysis
final class ClickHouse
{
    /**
     * @psalm-database-query $sql $params none
     */
    public function write(string $sql, array $params = []): void {}

    /**
     * @return list<array<string, mixed>>
     * @psalm-database-query $sql $params rows readonly
     */
    public function select(string $sql, array $params = []): array {}
}

function run(ClickHouse $db, string $sql): void {
    $db->write(
        'INSERT INTO users (name, bio) VALUES ({name:String}, {bio:String})',
        ['name' => 'admin', 'bio' => $_GET['bio'] ?? ''],
    );

    foreach ($db->select($sql) as $row) {
        echo (string) $row['bio']; // TaintedHtml
    }

    foreach ($db->select('SELECT name FROM users') as $user) {
        echo (string) $user['name']; // no issue (TaintedHtml without readonly)
    }
}
```

### `@psalm-database-prepare $sql`, `@psalm-database-execute [$params] [result]` and `@psalm-database-bind $key $value`

`prepare` returns a statement for the SQL given to `$sql`. The methods of the statement give the values of its
placeholders:

- `@psalm-database-execute $params`: the values given to `$params`, as for `@psalm-database-query`. Without `result`,
  the statement then holds the rows, to fetch with `@psalm-database-fetch`; with a `result`, the method returns them as
  that `result` says.
- `@psalm-database-bind $key $value`: the value given to `$value`, for the placeholder given to `$key` (`1` for the
  first `?`, `'bio'` or `':bio'` for `:bio`).
- `@psalm-database-bind ...$values`: the values given to `$values` and the parameters after it, one per placeholder
  in their order, as for `mysqli_stmt::bind_param()`.

```php
<?php // --taint-analysis
final class Connection
{
    /**
     * @psalm-database-prepare $sql
     */
    public function prepare(string $sql): Statement {}
}

final class Statement
{
    /**
     * @psalm-database-bind $param $value
     */
    public function bindValue(int|string $param, mixed $value): void {}

    /**
     * @psalm-database-execute $params
     */
    public function execute(array $params = []): void {}

    /**
     * @psalm-database-execute $params result
     */
    public function executeQuery(array $params = []): Result {}

    /**
     * @return array<string, mixed>|false
     * @psalm-database-fetch
     */
    public function fetch(): array|false {}
}

final class Result
{
    /**
     * @return list<array<string, mixed>>
     * @psalm-database-fetch rows
     */
    public function fetchAll(): array {}
}

function run(Connection $db): void {
    $insert = $db->prepare('INSERT INTO users (name, bio) VALUES (?, :bio)');
    $insert->bindValue(1, 'admin');
    $insert->bindValue('bio', $_GET['bio'] ?? '');
    $insert->execute();

    $select = $db->prepare('SELECT name, bio FROM users WHERE id = ?');
    $select->execute([1]);
    $user = $select->fetch();
    if ($user !== false) {
        echo (string) $user['bio'];  // TaintedHtml
        echo (string) $user['name']; // no issue
    }

    foreach ($db->prepare('SELECT bio FROM users')->executeQuery()->fetchAll() as $user) {
        echo (string) $user['bio']; // TaintedHtml
    }
}
```

### `@psalm-database-fetch [$result] [result]`

The method returns the rows held by the result given to `$result`, or, without `$result`, by the object it is called
on (a statement, a result). The last word says how, as in the table of `@psalm-database-query`; with the default
`result`, the method returns one row. See the example above.

### `@psalm-database-insert $table $data`, `@psalm-database-update $table $data` and `@psalm-database-select $table`

`insert` and `update` store each value of the array given to `$data` in the column its key names, in the table given
to `$table`, or a list of rows. `select` returns the rows of that table, as `SELECT *` gives them.

```php
<?php // --taint-analysis
final class Table
{
    /**
     * @psalm-database-insert $table $data
     */
    public function insert(string $table, array $data): void {}

    /**
     * @psalm-database-update $table $data
     */
    public function update(string $table, array $data, array $where): void {}

    /**
     * @return list<array<string, mixed>>
     * @psalm-database-select $table
     */
    public function select(string $table): array {}
}

function run(Table $db): void {
    $db->insert('users', ['name' => 'admin', 'bio' => '']);
    $db->update('users', ['bio' => $_GET['bio'] ?? ''], ['id' => 1]);
    $db->insert('posts', [['title' => 'Hello', 'body' => $_GET['body'] ?? '']]);
    $db->insert('tags', [[1, $_GET['tag'] ?? '']]);

    foreach ($db->select('users') as $user) {
        echo (string) $user['bio'];  // TaintedHtml
        echo (string) $user['name']; // no issue
    }

    foreach ($db->select('posts') as $post) {
        echo (string) $post['body'];  // TaintedHtml
        echo (string) $post['title']; // no issue
    }

    foreach ($db->select('tags') as $tag) {
        echo (string) $tag['label']; // TaintedHtml: a value without a column name can be in any column
    }
}
```

## `@psalm-flow ( <arg>, [ <arg>, ] ) -> $this-><name>` and `@psalm-flow $this-><name> -> return`

`<name>` is a parameter giving the name of the property, like `$name`, or `*` for any property.
See [Properties set and got by name](taint_flow.md#properties-set-and-got-by-name)

## `@psalm-flow ( <arg>, [ <arg>, ] ) -> $this->{key}` and `@psalm-flow $this->{key} -> return[key]`

Each property is set to, or returned under, its name as a key of the array.
See [Properties set and got by name](taint_flow.md#properties-set-and-got-by-name)

## `@psalm-flow ( <arg>, [ <arg>, ] ) -> $this-><property>[<key>]` and `@psalm-flow $this-><property>[<key>] -> return`

`<property>` is the name of the property, like `vars`. The optional `[<key>]` is the element of that array property
under the key given to a parameter, like `[$name]`, or `[*]` for any element.
See [A property and its elements](taint_flow.md#a-property-and-its-elements)
