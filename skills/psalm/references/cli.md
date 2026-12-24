# Psalm CLI

Every option: `vendor/bin/psalm --help`.

Run Psalm on the PHP version CI uses: a Psalm installed in a tool directory (`tools/psalm`,
`bamarni/composer-bin-plugin`) has its own lock file and may need a newer PHP than the package.

## Output formats

| `--output-format=` | For |
|---|---|
| `compact` | iterating: one line per issue; a mismatch on an array shape ends with the keys that fail (`; key 'period' is missing; offset 'id' expects int, string provided`), and the provided shape prints as `array{…}` when they name each one |
| `console` | snippets and the source → sink path of `SECURITY` findings |
| `count` | issue type → count, the size of a cleanup |
| `json-summary` | counts per type plus mixed / total expressions, as JSON |
| `by-issue-level` | sorted by the `errorLevel` from which each type is an error, for lowering `errorLevel` |
| `json` | every field of every issue, `taint_trace` included |
| `github`, `sarif`, `checkstyle`, `junit`, `codeclimate`, … | CI integrations |

`--report=FILE` writes a second report in the format of the file's extension (`.json`, `.sarif`,
`checkstyle.xml`, `count.txt`, …) next to the output on stdout; `scripts/summary.php` reads the JSON one.

## Cache and speed

- Psalm caches what it learns about each file, but every run checks all files: diff mode is disabled, and
  `--diff` and `--no-diff` have no effect. `--no-cache` runs without the cache, `--clear-cache` deletes it.
  `--read-only-cache` reads it and writes nothing.
- `--no-taint-analysis` skips taint analysis, for a faster run with less memory while iterating. Some type
  issues are only reported with taint analysis on, so the final run goes without it.
- Threads: one per CPU core by default, `--threads=N` to change it. Always one on Windows and without the
  `pcntl` and `posix` extensions, whatever the flag says.
- `--timeout=SECONDS` stops the run at the limit and exits `124`, with the issues of the files it analysed
  and no unused-code or taint issues. Only a file a worker analyses is interrupted: a hang is not with one
  thread, on Windows, without `pcntl` or `posix`, or with no more files than threads. Can't be combined with `--init`,
  `--set-baseline`, `--update-baseline` or `--alter`.

## Seeing more

- `--show-info=true` adds the issues the configured `errorLevel` doesn't count as errors, and `Trace` output.
  For a whole project, a JSON report and `scripts/summary.php` are easier to read.
- `--stats` (with `--output-format=console`) prints the share of expressions with a known type per file:
  the files with the most `mixed` are where typing pays off first. `--min-type-coverage=95` fails the run
  (exit `2`) when the share of the whole project drops below 95 %.
- `--php-version=8.3` analyses for another PHP version than the one in `composer.json`.

## Finding code

- `--find-references-to=` lists where a class (`App\Foo`), method (`App\Foo::bar`), property
  (`'App\Foo::$bar'`) or function (`App\baz`) is used.
- `--find-unused-psalm-suppress` reports suppressions that hide nothing.
- Unused code is reported by default (`findUnusedCode`); a run on single files skips it.
