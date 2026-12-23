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

Psalm exits with status `0` when it successfully completed and found no issues,
`1` when there was a problem running Psalm and `2` when it completed
successfully but found issues or the [type coverage](#minimum-type-coverage) is
below the minimum. Any exit status apart from those indicates some internal problem.

## Minimum type coverage

`--min-type-coverage` (or the [`minTypeCoverage`](configuration.md#mintypecoverage) config attribute) makes Psalm exit with status `2` when the type coverage is below the given percentage:

```bash
./vendor/bin/psalm --min-type-coverage=95
# STDERR: Type coverage 93.41% is below the minimum of 95.00%
```

Type coverage is the number in Psalm's summary line and on [Shepherd](#shepherd): the share of expressions whose inferred type is not `mixed`. Files in a `<directory ignoreTypeStats="true">` aren't counted.

Only full runs are checked: the option can't be combined with file paths, `--set-baseline` or `--update-baseline`, and the config attribute is skipped on such runs.

With `--overlay` or `--overlays-from` the exit statuses differ: `0` no new error, `2` new errors, `255` no answer.

## Testing what Psalm reports

`--verify` tests a plugin, stubs or a config against fixtures: PHP files in `fixtures/` next to the config that say what Psalm has to find in them. Declarations they share go to `support/`. Both directories have to be in `<projectFiles>`.

```php
<?php // tests/psalm/fixtures/Example.php

use function Psalm\Testing\assertType;

$one = assertType('1', 1); // the exact type; returns the value
assertType('int', $one);   // UnmetExpectation: assertType(): expected int, actual 1
assertType('?', $one);     // UnmetExpectation: assertType(): "?" is not a type (Unexpected token ?), actual 1

nope();         // error: UndefinedFunction
nope();         // error: UndefinedFunction "Function nope does not exist"
outer(inner()); // error: UndefinedFunction "outer", UndefinedFunction "inner"
// error: UndefinedFunction
nope(
    1,
);
```

```bash
./vendor/bin/psalm -c tests/psalm/psalm.xml --verify
```

- An `// error:` comment (or `# error:`) lists the errors of its line, or of the next line of code if it is alone on its line. Each item takes one error, and a text is a part of its message. The errors are those left after issue levels and suppressions; an info issue doesn't count. A `ParseError` can't be expected: the parser may drop code after it.
- Any other error fails the run, as does an expectation that isn't met, reported as [UnmetExpectation](issues/UnmetExpectation.md). An error a comment expects becomes an info issue.
- `assertType()` only exists with `--verify`. Its parameters are `$expected` and `$value`. Call it by its name, not through a variable or a string such as `array_map('Psalm\Testing\assertType', ...)`. It has to see the same type each time Psalm analyzes the call, such as in the classes using a trait. It doesn't know the `@psalm-type` aliases of the file.
- The fixtures are the `*.php` files of the two directories. Comments only count there.
- The baseline isn't used. The scan caches are; add `--no-cache` if a hook that runs during the scan is outside the directory of the plugin class. File paths, `--set-baseline`, `--update-baseline` and the options that clear or consolidate a cache are refused.

| Instead of | Write |
|---|---|
| `/** @psalm-check-type-exact $x = list<int> */` | `assertType('list<int>', $x);` |

| Exit status | |
|---|---|
| `0` | Psalm analyzed all fixtures and found what they expect, and nothing else |
| `2` | An expectation isn't met, there is another error, or the [type coverage](#minimum-type-coverage) is too low |
| `255` | Something wasn't checked: a fixture in `<ignoreFiles>` or that Psalm could not analyze to its end (some parse errors), an `assertType()` in dead code, a crash, no fixtures |

`--verify=PATH` also creates a JSON receipt for test runners, as the last thing a run does. `PATH` must not exist. Its `version` is `1`; keys may be added.

| Key | |
|---|---|
| `psalm`, `exit_code`, `plugins` | The version, the exit status and the plugin classes of the run |
| `analyzed` | The files Psalm analyzed to their end |
| `calls` | By file and byte offset, what each analysis of an `assertType()` call saw: `line`, `expected`, `actual`, `mismatch` (`null` if there is none) and `bless`, the actual type as it can be written there |
| `issues` | Every issue as in the JSON report, before the fixtures' expectations are applied |
| `failed_policy` | Why the run fails without an issue, such as the type coverage, or `null` |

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

Use `--threads=[n|auto]` to run Psalm’s analysis in a number of threads (`auto`, the default, uses one per CPU core).

Every run checks all files. Diff mode, which checked only the files changed since the last run, is disabled, so `--diff` and `--no-diff` are accepted but have no effect.

Data from the last run is stored in the *cache directory*, which may be set in [configuration](./configuration.md).
If you are running Psalm on a build server, you may want to configure the server to ensure that the cache directory
is preserved between runs.

### Consolidating the cache

`--consolidate-cache` merges the cache entries of the project into an index and a data file per cache, without analysing anything.
On a build server this means saving and restoring a handful of files instead of tens of thousands.

```bash
# restore the cache directory with your CI's cache step
vendor/bin/psalm                      # analyses, writes cache entries as separate files
vendor/bin/psalm --consolidate-cache  # no analysis: merges them into an index and a data file per cache
# save the cache directory with your CI's cache step
```

A run reads the index of a consolidated cache and then only the entries it needs.
Entries written by later runs are stored as separate files again, so consolidate after the last run before saving the cache.
With `ext-zstd` the consolidated cache is compressed with a dictionary made from its entries, which makes it about a third smaller than the separate entries.
With another compressor it takes more disk space than the separate files, because each entry stays compressed on its own.

### Reading the cache without writing to it

`--read-only-cache` reads the cache of an earlier run and writes nothing to the cache directory, for example in CI jobs that restore a cache they must not change:

```bash
vendor/bin/psalm                                      # writes the cache
vendor/bin/psalm --read-only-cache                    # reads it
vendor/bin/psalm --read-only-cache --error-level=3    # has no cache with this error level: scans every file, and says so
```

Under `--read-only-cache`, `Config::getCacheDirectory()` returns `null`, so plugins have no directory to write to.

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
