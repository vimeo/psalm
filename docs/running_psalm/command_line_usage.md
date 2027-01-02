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

## Output format

`--output-format` picks the format printed on stdout. Without it Psalm prints `console`, or `compact` (one line per issue, no snippets) when an AI coding agent is driving the shell (see [Running Psalm from AI coding agents](ai_agents.md)):

```
ERROR src/Foo.php:12:5 InvalidReturnType: The declared return type 'string' for foo is incorrect, got 'int'
```

A type mismatch on an array shape ends with the keys that do not fit. When these name each key that fails, the provided shape prints as `array{…}`:

```
ERROR src/b.php:8:12 InvalidArgument: Argument 1 of report expects array{id: int, period: string}, but array{…} provided; key 'period' is missing; offset 'id' expects int, string provided
```

An explicit `--output-format` always wins, and `--report=FILE` is not affected:

```bash
./vendor/bin/psalm --output-format=console
```

## Explaining an issue

`--explain` prints the documentation of an issue: what it means, an example and how to fix it. It takes an issue type, a shortcode (the number in the `https://psalm.dev/083` link behind each reported issue) or a psalm.dev link, works offline and needs no config file:

```bash
./vendor/bin/psalm --explain=PossiblyNullReference
./vendor/bin/psalm --explain=83
./vendor/bin/psalm --explain=https://psalm.dev/083
```

All three print the same Markdown page and exit with status `0`. For an unknown issue Psalm prints `Unknown issue: …` to stderr and exits with status `1`.

## Statistics

At the end of a run Psalm prints (except [for an AI agent](ai_agents.md#what-changes-under-an-agent)) how long it took, how much memory it used and how much of the code it could infer types for, plus the output of `--stats` and [`--debug-performance`](performance.md) if you give them. With any output format other than `console`, `phpstorm` and `github` (`json`, `checkstyle`, `sarif`, …) this goes to stderr, so that stdout stays the report; `--no-progress` leaves stderr empty.

## Exit status

Psalm exits with status `0` when it successfully completed and found no errors (it may have found
[info issues](error_levels.md), which `--show-info=true` prints),
`1` when there was a problem running Psalm and `2` when it completed
successfully but found errors or the [type coverage](#minimum-type-coverage) is
below the minimum, and `124` when it stopped at its [time limit](#time-limit). In GitHub Actions, a taint analysis
that writes a SARIF report exits with status `0` instead of `2`, so that the next step can upload the report. Any exit status apart from those indicates some internal problem.

## Minimum type coverage

`--min-type-coverage` (or the [`minTypeCoverage`](configuration.md#mintypecoverage) config attribute) makes Psalm exit with status `2` when the type coverage is below the given percentage:

```bash
./vendor/bin/psalm --min-type-coverage=95
# STDERR: Type coverage 93.41% is below the minimum of 95.00%
```

Type coverage is the number in Psalm's summary line and on [Shepherd](#shepherd): the share of expressions whose inferred type is not `mixed`. Files in a `<directory ignoreTypeStats="true">` aren't counted.

Only full runs are checked: the option can't be combined with file paths, `--set-baseline` or `--update-baseline`, and the config attribute is skipped on such runs.

With `--overlay` or `--overlays-from` the exit statuses differ: `0` no new error, `2` new errors, `255` no answer.

## Time limit

`--timeout=SECONDS` limits the whole run, restarts of PHP included. At the limit Psalm starts no other file, waits at most 5 seconds for the files its workers are analysing, reports the issues of the files it analysed and exits with status `124`, whatever it found:

```bash
./vendor/bin/psalm --timeout=300
# ERROR src/A.php:12:5 InvalidReturnType: ...
# Analysis stopped after 300s (timeout) during ANALYSIS: 1840/2000 files analyzed; in flight: src/B.php
```

With formats other than `console`, `phpstorm` and `github` the last line goes to stderr, unless [an AI agent](ai_agents.md) runs Psalm; a SARIF report has `executionSuccessful: false`. A stopped run reports no issue that needs the whole project (unused code, taint analysis, unused suppressions and baseline entries), prints no `--stats`, sends nothing to Shepherd and writes no cache of the results. `--init`, `--set-baseline`, `--update-baseline`, `--alter`, `--find-references-to`, `--generate-stubs`, `--generate-json-map` and `--dump-taint-graph` can't be combined with it. If the limit passes while files are being scanned, no file is analysed.

Only a file a worker analyses is interrupted at the limit. A file that hangs is not interrupted with `--threads=1`, on Windows or without `pcntl` or `posix`, when there are no more files than threads (`psalm --timeout=60 src/Foo.php`), in a scan of 512 files or fewer, or in the autoloaders, the plugin boot and the taint resolution.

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
| `2` | An expectation isn't met, there is another error, or the [type coverage](#minimum-type-coverage) is too low |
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

The run is as if the other files weren't in `fixtures/`: Psalm neither scans, analyzes nor reports them. `support/` and the rest of the project stay, with the same config and the same scan caches.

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

- These are unused classes, methods, properties, return values and parameters of non-private methods, `ClassMustBeFinal`, `MissingImmutableAnnotation`, `MissingInterfaceImmutableAnnotation`, `UnusedPsalmSuppress`, `UnusedIssueHandlerSuppression` and the [type coverage](#minimum-type-coverage).
- In a file of `support/` that you didn't select, Psalm skips such an expected error if it isn't met.
- A path outside `fixtures/` and `support/`, or a file that isn't in `<projectFiles>` or is in `<ignoreFiles>`, is refused with exit status `1`.

### Files and options

- Declarations the fixtures share go into `support/` next to `fixtures/`. Add it to `<projectFiles>` too.
- Comments and `assertType()` calls count in every file of `<projectFiles>`. In `fixtures/` and `support/`, a file Psalm didn't analyze fails the run.
- Psalm doesn't follow links to directories by itself. A link in `fixtures/` or `support/` to PHP files that `<projectFiles>` doesn't include fails the run. Include them with `<directory name="fixtures" resolveSymlinks="true"/>`, or name the directory it leads to.
- The baseline isn't used, the scan caches are. Add `--no-cache` if a hook that runs during the scan is outside the directory of the plugin class.
- `--timeout`, `--init`, `--init-ci` and the options that write a baseline, or clear or consolidate the cache, are refused with exit status `1`.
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
| `issues` | Every issue as in the JSON report, before the expectations are applied |
| `failed_policy` | Why the run fails without an issue, such as the type coverage, or `null` |
| `selection` | The absolute paths the run was [limited to](#some-of-the-fixtures), or `null` for all fixtures |

## Overlay analysis

`--overlay=ORIGINAL=REPLACEMENT` (repeatable) and `--overlays-from=FILE|-` report the issues that would be new if files had other contents, without changing anything on disk or in the cache. They need a reference index, written by a normal run with `--record-references`. `--overlay-timeout=SECONDS` limits the run from its start. See [Overlay analysis](overlays.md). Overlay analysis is experimental: these options and the JSON output may change in any release, but the exit statuses keep their meaning.

## Shepherd

[Shepherd](https://shepherd.dev) is a free service for public GitHub projects that stores the results of your CI Psalm runs and shows your type coverage over time, with README badges.

Add `--shepherd` to the Psalm command that runs in CI:

```bash
./vendor/bin/psalm --shepherd
```

The coverage history and the badges use the runs on the default branch of your repository. Psalm reports to Shepherd from GitHub Actions and other popular CI services, and from any other CI when the checkout has a GitHub remote.

See [Using Shepherd](shepherd.md) for badges, what is sent, and how to send reports to your own endpoint.

## Finding out why Psalm is slow

`--debug-performance` (or `--profile`) prints the stages of a run, the slowest files and the hottest statements and functions. `--debug-performance=PATH` also writes the measurements as JSON (the path needs the `=`):

```bash
./vendor/bin/psalm --no-cache --debug-performance=psalm-perf.json
```

See [Finding out why Psalm is slow](performance.md) for how to read the profile.

## Running Psalm faster

To run Psalm up to 50% faster, use the [official docker image](https://psalm.dev/docs/running_psalm/installation/#docker-image).  

Use `--threads` to set the number of threads Psalm scans and analyses with:

```bash
./vendor/bin/psalm --threads=4    # 4 threads
./vendor/bin/psalm --threads=auto # the threads setting of the config, or else one per CPU Psalm may use, within a CPU limit of the container (the default)
./vendor/bin/psalm --threads=-2   # two fewer than the CPUs Psalm may use, at least 1
./vendor/bin/psalm --threads=50%  # half of the CPUs Psalm may use, rounded down, at least 1
```

`--scan-threads` takes the same values for the scan phase only.

Every run checks all files. With `--diff` Psalm only analyses again those that a change since the last run with `--diff` reaches, and reports the same issues:

```bash
./vendor/bin/psalm --diff # analyses every file, and keeps the result of each
./vendor/bin/psalm --diff # analyses the files that changed, and those that use what changed in them
```

A change of the config, of `composer.lock`, of the PHP version or of an option makes Psalm analyse every file again.

`--diff` has no effect if a plugin doesn't [declare all the files it reads](plugins/authoring_plugins.md#declaring-the-files-your-plugin-reads): Psalm names these plugins in a warning and analyses every file.

Psalm keeps data of the last run in a cache. Preserve it between runs on a build server, see [Caching](caching.md).

## Memory limit

Psalm runs without a memory limit unless you give one with `--memory-limit` or the `PSALM_MEMORY_LIMIT` environment variable:

```bash
export PSALM_MEMORY_LIMIT=4G
./vendor/bin/psalm                   # 4G
./vendor/bin/psalm --memory-limit=8G # 8G, the option wins
```

The limit applies to each process, so a run with N workers can use more than that in total. `--use-ini-defaults` ignores the variable.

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
