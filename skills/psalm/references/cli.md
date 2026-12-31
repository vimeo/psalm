# Psalm CLI

Every option: `vendor/bin/psalm --help`; details: `docs/running_psalm/command_line_usage.md`.

Run Psalm on the PHP version CI uses: a Psalm installed in a tool directory (`tools/psalm`,
`bamarni/composer-bin-plugin`) has its own lock file and may need a newer PHP than the package.

| `--output-format=` | For |
|---|---|
| `compact` | iterating: one line per issue |
| `console` | snippets and the source → sink path of `SECURITY` findings |
| `count` | issue type → count, the size of a cleanup |
| `by-issue-level` | sorted by the `errorLevel` from which each type is an error, for lowering `errorLevel` |
| `json-summary` | counts per type plus mixed / total expressions, as JSON |
| `json` | every field of every issue, `taint_trace` included |

- `--report=FILE.json` writes a JSON report next to the normal output, for `scripts/summary.php`.
- `--type-report=FILE.jsonl` writes the types Psalm infers for assignments, calls, property reads and return values,
  one per line. The same code gives the same file: compare the files of two runs to see which types a change to the
  code, a plugin or a stub affects. Format: `docs/running_psalm/type_report.md`.
- `--no-taint-analysis` is faster while iterating. Some type issues are only reported with taint analysis on, so
  the final run goes without it.
- `--stats` (with `--output-format=console`) prints the share of expressions with a known type per file: typing
  pays off first in the files with the most `mixed`.
- `--find-references-to=` takes a class (`App\Foo`), a method (`App\Foo::bar`), a property with its `$`
  (`'App\Foo::$bar'`) or a function.
- `--test` checks a plugin, stubs or a config against the files in `fixtures/` next to the config:
  `// error: IssueType "text"` for an error of the line (alone on a line: of the next line of code and its
  docblock), `Psalm\Testing\assertType('T', $value)` for a type. Exit `0`: all hold, `2`: one does not, or another
  error, `255`: something was not checked, `1`: an option or the config is wrong. `--test fixtures/A.php` leaves
  out the other fixtures, and the issues that need the whole project (unused code, `ClassMustBeFinal`,
  `UnusedPsalmSuppress`): finish with a run without paths.
- Every run checks all files: `--diff` has no effect. Threads: always one on Windows and without the `pcntl` and
  `posix` extensions.
- `--init --error-level=N` creates `psalm.xml` with that level; without a level Psalm analyses the project to pick
  one. The plugins `composer.json` requires can change the new config: the output says which did. `--force`
  replaces an existing config, and what was configured in it is lost.
- Without a level, `--init` also prints the errors and issue types of the next run. Run the command it prints under
  `Next:`, which repeats the options that change the issues and that `psalm.xml` doesn't hold, such as `--plugin` or
  `--no-taint-analysis`.
- `--timeout=SECONDS` stops the run at the limit and exits `124`, with the issues of the files it analysed
  and no unused-code or taint issues. Only a file a worker analyses is interrupted: a hang is not with one
  thread, on Windows, without `pcntl` or `posix`, or with no more files than threads. Can't be combined with
  `--init`, `--set-baseline`, `--update-baseline`, `--type-report` or `--alter`.
