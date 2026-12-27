# Running Psalm

Once you've set up your config file, you can run Psalm from your project's root directory with
```bash
./vendor/bin/psalm
```

and Psalm will scan all files in the project referenced by `<projectFiles>`.

If you want to run on specific files, use
```bash
./vendor/bin/psalm file1.php [file2.php...]
```

## Command-line options

Run with `--help` to see a list of options that Psalm supports.

## Statistics

At the end of a run Psalm prints how long it took, how much memory it used and how much of the code it could infer types for, plus the output of `--stats` and [`--debug-performance`](performance.md) if you give them. With any output format other than `console`, `phpstorm` and `github` (`json`, `checkstyle`, `sarif`, …) this goes to stderr, so that stdout stays the report; `--no-progress` leaves stderr empty.

## Exit status

Psalm exits with status `0` when it successfully completed and found no issues,
`1` when there was a problem running Psalm and `2` when it completed
successfully but found some issues. Any exit status apart from those indicate
some internal problem.

## Shepherd

Psalm currently offers some GitHub integration with public projects.

Add `--shepherd` to send information about your build to https://shepherd.dev.

Currently, Shepherd tracks type coverage (the percentage of types Psalm can infer) on `master` branches.

## Finding out why Psalm is slow

`--debug-performance` (or `--profile`) prints the stages of a run, the slowest files and the hottest statements and functions. `--debug-performance=PATH` also writes the measurements as JSON (the path needs the `=`):

```bash
./vendor/bin/psalm --no-cache --debug-performance=psalm-perf.json
```

See [Finding out why Psalm is slow](performance.md) for how to read the profile.

## Running Psalm faster

Psalm has a couple of command-line options that will result in faster builds:

- `--threads=[n]` to run Psalm’s analysis in a number of threads
- `--diff` which only checks files you’ve updated since the last run (and their dependents).

In Psalm 4 `--diff` is turned on by default (you can disable it with `--no-diff`).

Data from the last run is stored in the *cache directory*, which may be set in [configuration](./configuration.md).
If you are running Psalm on a build server, you may want to configure the server to ensure that the cache directory
is preserved between runs.

Running them together (e.g. `--threads=8 --diff`) will result in the fastest possible Psalm run.

## Memory limit

Psalm runs without a memory limit unless you give one with `--memory-limit` or the `PSALM_MEMORY_LIMIT` environment variable:

```bash
export PSALM_MEMORY_LIMIT=4G
./vendor/bin/psalm                   # 4G
./vendor/bin/psalm --memory-limit=8G # 8G, the option wins
```

The limit applies to each process, so a run with N workers can use more than that in total. `--use-ini-defaults` ignores the variable.

## Testing what Psalm reports

`--test` tests a plugin, stubs or a config against fixtures: PHP files that say which types and errors Psalm has to find in them. Put them into `fixtures/` next to the config:

```xml
<!-- tests/psalm/psalm.xml -->
<psalm errorLevel="1">
    <projectFiles>
        <directory name="fixtures"/>
    </projectFiles>
    <!-- your <plugins> or <stubs> -->
</psalm>
```

```php
<?php // tests/psalm/fixtures/Example.php

use function Psalm\Testing\assertType;

$json = file_get_contents('data.json');

assertType('string|false', $json); // the type Psalm has to infer
echo strlen($json);                // error: PossiblyFalseArgument
```

```bash
./vendor/bin/psalm -c tests/psalm/psalm.xml --test
```

| Exit status | Meaning |
|---|---|
| `0` | Psalm checked all fixtures, or [those you selected](#some-of-the-fixtures), and found what they expect, and nothing else |
| `1` | Psalm can't start: an option or the config is wrong, or the Composer autoloader is missing |
| `2` | An expectation isn't met, or there is another error |
| `255` | Something wasn't checked ([UncheckedTest](issues/UncheckedTest.md)), or Psalm crashed or was ended by a plugin |

### Expected errors

An `// error:` or `# error:` comment lists the errors of its line. Alone on a line, it is about the next line of code and the docblock between them:

```php
nope();         // error: UndefinedFunction
nope();         // error: UndefinedFunction "nope does not exist"
outer(inner()); // error: UndefinedFunction "outer", UndefinedFunction "inner"

// error: UndefinedFunction
nope(
    1,
);

// error: UndefinedDocblockClass
/**
 * @param Missing $value
 */
function f($value): void {}
```

- Each item takes one error. The text in quotes is a part of its message, without escapes: quote a shorter part if it holds `",`.
- An item without an error is an [ErrorCommentMismatch](issues/ErrorCommentMismatch.md). An error without an item fails the run too.
- Suppressed issues and info issues don't count. A `ParseError` can't be expected.

### Expected types

`assertType($expected, $value)` compares the exact type and returns the value. Only `psalm --test` knows it: there is no PHP function to run.

```php
$one = assertType('1', 1);
assertType('int', $one); // AssertTypeMismatch: Expected int, actual 1
```

- `assertType('list<int>', $x)` replaces `/** @psalm-check-type-exact $x = list<int> */`.
- Call it by its name. Psalm may miss a call through a variable or a string without telling you.
- `@psalm-type` aliases don't work in the expected type.

### Some of the fixtures

Paths select files and directories in `fixtures/` or `support/`:

```bash
./vendor/bin/psalm -c tests/psalm/psalm.xml --test tests/psalm/fixtures/Example.php
```

The run is as if the other files weren't in `fixtures/`: Psalm neither scans, analyzes nor reports them. `support/` and the rest of the project stay, with the same config.

So a fixture must not need another one, and none may change what Psalm finds in it. Shared declarations go into `support/`, and if a fixture has several files, select them all or their directory:

```php
<?php // fixtures/Page.php

echo Input::name();
// UndefinedClass: fixtures/Input.php declares Input and isn't selected
```

It is an [UncheckedTest](issues/UncheckedTest.md) if the autoloader leads Psalm to a fixture that isn't selected.

Psalm analyzes a trait for each class that uses it, and some of them may be in the other fixtures. So `// error:` comments and `assertType()` calls in a trait are only checked in a run without paths, wherever the trait is:

```php
<?php // fixtures/Example.php

trait HasId
{
    public function id(): int
    {
        return assertType('int', $this->id);
        // UncheckedTest: Only a run of --test without paths checks what a trait expects
    }
}

final class User { use HasId; public int $id = 1; }

assertType('int', (new User())->id()); // checked
```

Psalm doesn't notice an error in a trait that only a class in another fixture causes, or a tainted value that another fixture passes to a function of a selected one.

A run with paths doesn't replace one without, as it leaves out what needs the whole project:

```php
<?php // fixtures/Example.php

final class A {}
// no issue: whether A is used is unknown

final class B {} // error: UnusedClass
// UncheckedTest: Only a run of --test without paths can check this error: UnusedClass
```

- These are unused classes, methods, properties, return values and parameters of non-private methods, `ClassMustBeFinal`, `UnusedPsalmSuppress` and `UnusedIssueHandlerSuppression`.
- In a file of `support/` that you didn't select, Psalm skips such an expected error if it isn't met.
- A path outside `fixtures/` and `support/`, or a file that isn't in `<projectFiles>` or is in `<ignoreFiles>`, is refused with exit status `1`.

### Files and options

- Declarations the fixtures share go into `support/` next to `fixtures/`. Add it to `<projectFiles>` too.
- Comments and `assertType()` calls count in every file of `<projectFiles>`. In `fixtures/` and `support/`, a file Psalm didn't analyze fails the run.
- Psalm doesn't follow links to directories by itself. A link in `fixtures/` or `support/` to PHP files that `<projectFiles>` doesn't include fails the run. Name the directory it leads to in `<projectFiles>`. If the target of the link is an absolute path, `<directory name="fixtures" resolveSymlinks="true"/>` includes it too.
- Psalm 6 stops at some errors. If such an error is expected, the code after it fails the run as an [UncheckedTest](issues/UncheckedTest.md). But an error in the rest of the same expression goes unnoticed, such as in the arguments of the call: `$x->foo(missing()); // error: NullReference` passes if `$x` is null. Psalm 7 finds most of these. Give the arguments a statement of their own.
- The baseline and the caches aren't used, so `--no-cache` isn't needed.
- With [taint analysis](../security_analysis/index.md), `--test` reports the other issues too. On Psalm 6, unused variables, `foreach` values and parameters of functions and closures, `ComplexFunction` and `ComplexMethod` are the exception: an `// error:` comment for one isn't met. Test those with a config without taint analysis.
- `--init` and the options that write a baseline, or clear or consolidate the cache, are refused with exit status `1`.
- Options go before the paths of `--test`: one after a path is refused with exit status `1`.
- An `exit()` in your code or in a plugin doesn't hide a failure, also in a shutdown function. An `exit()` in a destructor can: it replaces the exit status of the run.

### JSON receipt

`--test --test-receipt=PATH` also writes what Psalm found, for test runners. `PATH` must not exist yet. A run that crashes leaves no receipt. For the verdicts, add `--report=report.json`.

| Key | Value |
|---|---|
| `version` | `1`. New keys may be added to this version |
| `psalm`, `exit_code`, `plugins` | The version, the exit status and the plugin classes of the run |
| `plugin_files` | For each class in `plugins`, the real path of the file that defines it |
| `file_plugins` | For each plugin given as a file, the real path of the file that defines its class. The key is the value of `--plugin`, or the `filename` of `<plugin>`, with the base directory of the config in front if it is relative |
| `analyzed` | The files Psalm analyzed to their end |
| `calls` | By file and byte offset, what each analysis of an `assertType()` call saw: `line`, `expected`, `actual`, `mismatch` (why they differ, or `null`) and `suggested_type` (the actual type as you can write it there, or `null`) |
| `issues` | Every issue as in the JSON report, before the expectations are applied, with `is_security` (whether it is a `Tainted*` issue) and `cwe_ids` (the CWE weaknesses it flags) |
| `failed_policy` | Why the run fails without an issue: always `null` in Psalm 6 |
| `selection` | The absolute paths the run was [limited to](#some-of-the-fixtures), or `null` for all fixtures |

## Reviewing issues in your IDE of choice

Psalm now offers a `psalm-review` tool which allows you to manually review issues one by one in your favorite IDE.  

```bash
./vendor/bin/psalm-review report.json [code|phpstorm|code-server] [ inv|rev|[~-]IssueType1 ] [ [~-]IssueType2 ] ...
```

The tool may also be run using the main `psalm` entry point, useful for example when working with the phar:

```bash
./vendor/bin/psalm.phar --review report.json [code|phpstorm|code-server] [ inv|rev|[~-]IssueType1 ] [ [~-]IssueType2 ] ...
```

`psalm-review` parses the Psalm JSON report in report.json (generated using `vendor/bin/psalm --report=report.json`) and opens the specified IDE at the line and column of the issue, one by one for all issues; press enter to go to the next issue, `q` to quit.

The IDE argument is optional when running inside a supported IDE's integrated terminal — PhpStorm, VS Code, and code-server are auto-detected via environment variables. When running from an external terminal, the IDE must be specified explicitly.

The extra arguments may be used to filter only for issues of the specified types, or for all issues except the specified types (with the `~` or `-` inversion).  

The `rev` or `inv` keywords may be used to start from the end of the report instead of at the beginning.  
