# Type report

`--type-report=PATH` writes the types Psalm infers for the analysed files:

```bash
./vendor/bin/psalm --type-report=types.jsonl
```

The same code gives the same file, whatever the threads, the cache and the directory of the project (but see [the limits](#limits)). Compare the files of two runs to review how a new version of Psalm, a plugin, a stub or an edit changes the types:

```bash
jq -c 'del(.line)' before.jsonl > before
jq -c 'del(.line)' after.jsonl > after
diff -u before after
```

Without `line`, an added line of code doesn't change the entries after it.

The report doesn't change the issues Psalm finds or prints. `--report=PATH` writes those, also in the same run.

## Format

The file is in the [JSON Lines](https://jsonlines.org) format, in UTF-8. The first line has the version of the format, and each other line has one entry. The version changes when a change to the format can break a program that reads it. A new field is no such change.

```php
<?php // src/Cart.php

namespace App;

trait Fluent
{
    public function with(int $id): static
    {
        return $this;
    }
}

final class Cart
{
    use Fluent;

    /** @var array<int, string> */
    private array $names = [];

    /** @param list<array{id: int, name: string}> $rows */
    public function fill(array $rows): int
    {
        foreach ($rows as ['id' => $id, 'name' => $name]) {
            $this->names[$id] = trim($name);
        }

        return count($this->names);

        $this->fill([]);
    }
}

final class Order
{
    use Fluent;
}
```

```json
{"format":"psalm-types","version":1}
{"file":"src/Cart.php","line":7,"in":"App\\Fluent::with","kind":"return","expr":"","types":[{"type":"App\\Cart&static","classes":["App\\Cart"]},{"type":"App\\Order&static","classes":["App\\Order"]}]}
{"file":"src/Cart.php","line":21,"in":"App\\Cart::fill","kind":"return","expr":"","type":"int<0, max>"}
{"file":"src/Cart.php","line":23,"in":"App\\Cart::fill","kind":"assign","expr":"foreach ($rows as ['id' => $id, 'name' => $name]) → $id","type":"int"}
{"file":"src/Cart.php","line":23,"in":"App\\Cart::fill","kind":"assign","expr":"foreach ($rows as ['id' => $id, 'name' => $name]) → $name","type":"string"}
{"file":"src/Cart.php","line":24,"in":"App\\Cart::fill","kind":"assign","expr":"$this->names[$id] = trim($name)","type":"non-empty-array<int, string>"}
{"file":"src/Cart.php","line":24,"in":"App\\Cart::fill","kind":"property","expr":"$this->names","type":"non-empty-array<int, string>"}
{"file":"src/Cart.php","line":24,"in":"App\\Cart::fill","kind":"call","expr":"trim($name)","type":"string"}
{"file":"src/Cart.php","line":27,"in":"App\\Cart::fill","kind":"call","expr":"count($this->names)","type":"int<0, max>"}
{"file":"src/Cart.php","line":27,"in":"App\\Cart::fill","kind":"property","expr":"$this->names","n":2,"type":"array<int, string>"}
{"file":"src/Cart.php","line":29,"in":"App\\Cart::fill","kind":"method","expr":"$this->fill([])","type":null}
```

| Field | Content |
|---|---|
| `file` | The path, relative to the directory of the project, always with `/`, also on Windows |
| `line` | The line, for a reader: it is not a part of the key |
| `in` | The function, the method or the property hook the code is in, empty for code outside of these. Code in a closure is in the function around it. A method of an anonymous class is in `App\f/App\Base@anonymous::method` |
| `kind` | See below |
| `expr` | The code without comments, as Psalm prints it: `function () {…}`, `fn() => …`, `match ($x) {…}`, `new class {…}`. Code longer than 160 bytes is cut in the middle and ends in a hash of all of it, ` ~1f2e3d4c` |
| `n` | From `2`, for the second and later entries with the same `file`, `in`, `kind` and `expr` |
| `type` | The type, or `null` if Psalm has none |
| `types` | Instead of `type`: the types of code in a trait, if it has different ones for the classes using the trait. The type `null` has the classes Psalm has no type for, for example because the code is unreachable in them |

The `classes` of `types` are named as in `in`. The second class with the same name in a file has `#2` after it: `App\f/class@anonymous#2`. The file comes before an anonymous class that is outside any function or class: `src/a.php:class@anonymous`. If an anonymous class using the trait is itself in a trait, the class using that one comes first: `App\Cart > App\Fluent::make/class@anonymous`.

`file`, `in`, `kind`, `expr` and `n` are the key of an entry: no two entries have the same one. An edit elsewhere in the file doesn't change it.

| `kind` | `type` |
|---|---|
| `assign` | What the variable or the property holds after `=`, `=&`, `+=`, `??=`, `++`, …, or as the key or the value of a `foreach`. An assignment to an item (`$a['k'] = 1`) has the type of the array. One with several targets has an entry for each: `[$a, $b] = f() → $a` |
| `call`, `method`, `static-method`, `new` | What the call returns, or the closure for `strlen(...)` and `strlen(?)`. On the right side of a `\|>`, `strlen(...)` has what the call returns |
| `property`, `static-property` | What the property holds where it is read. In a write to an item (`$this->items[] = 1`), what it holds after the write |
| `return` | What the body of a function, a method, a closure or a property hook returns, whatever it declares |

Each type is what the analysis ends with: for the code of a loop, that of any iteration, not only of the first one. After `$box = new Box(5); $box->set('a');`, the type of `$box = new Box(5)` is `Box<'a'|5>`.

## Names in types

The text of a type doesn't depend on where the project is, nor on where in a file a class without a name is:

| Text | Meaning |
|---|---|
| `App\Base@anonymous`, `class@anonymous` | An anonymous class, named after its parent class or its first interface. Its name in a string, as from `__METHOD__`, is the same |
| `T:fn-{closure} as object` | A template of a closure |
| `'{root}/src'`, `'{root}/..'` | A string that starts with the path of the project, or of a directory above it. A scheme can come before it: `'file://{root}/src'`. The rest of the string has `/` for `\` on Windows |
| `array{'{root}/a': 1, '{root}/a#2': 2}` | Different keys that get the same text are numbered |
| `'Lorem ipsum … est laborum ~1f2e3d4c'` | A string longer than 80 bytes: its start, its end and a hash of all of it |

Bytes that aren't valid UTF-8 are written as in a URL, `%FF`. A text with such bytes also ends in its hash: the file `\xFF.php` is `src/%FF.php ~1f2e3d4c`.

## Limits

* A type is `null` if the code isn't analysed (it is unreachable, no class uses the trait, or Psalm stopped before it because of an error), or if it reads or calls something that doesn't exist. If Psalm stopped in a body, its `return` entry still has a type, with what Psalm takes the rest to return, as in the message of `MissingReturnType`.
* A file with a parse error has no entries. If two files declare the same class, the first has the entries of the class with the type `null`, and the second has no entries.
* An expression added before an equal one in the same function shifts the `n` of the later ones.
* Constant expressions have no entries: the values of constants, enum cases and property defaults, and the arguments of attributes.
* Some types still depend on the directory of the project: a type computed from its path, like that of `strlen(__DIR__)`, and a string with the path after other text. Directories of the top level, like `/home`, are left as they are. In a project in `/app`, any string that starts with `/app/` is taken for a path in it. The same goes for the directories above: in a project in `/var/www/html`, the type of `'/var/www/storage'` is `'{root}/../storage'`.
* Only the analysed files have entries, not those they include.
* `--type-report` can't be combined with [`--timeout`](command_line_usage.md#time-limit) or with [overlays](overlays.md), which don't analyse all the code.
