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
| `json` | every field of every issue, `taint_trace` included |

- `--report=FILE.json` writes a JSON report next to the normal output, for `scripts/summary.php`.
- `--no-taint-analysis` is faster while iterating. Some type issues are only reported with taint analysis on, so
  the final run goes without it.
- `--stats` (with `--output-format=console`) prints the share of expressions with a known type per file: typing
  pays off first in the files with the most `mixed`.
- Every run checks all files: `--diff` has no effect. Threads: always one on Windows and without the `pcntl` and
  `posix` extensions.
