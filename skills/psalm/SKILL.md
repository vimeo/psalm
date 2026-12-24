---
name: psalm
description: Use when running Psalm, fixing its ERROR or SECURITY (taint) issues, writing Psalm type annotations (generics, array shapes, assertions), editing psalm.xml, or checking whether a Psalm result is a bug.
---

# Psalm

Notes for the Psalm version this skill ships with. The full docs of the installed version are in
`vendor/vimeo/psalm/docs/` (online: https://psalm.dev/docs/). Paths like `scripts/…` and `references/…`
are relative to this skill's directory.

## Workflow

When `composer.json` has a script running Psalm (its config outside the root, e.g. `tools/psalm/psalm.xml`
of a bamarni-bin tool), use it wherever this skill says `vendor/bin/psalm`, with arguments after `--`:
`composer psalm -- --output-format=compact src/Foo.php`.

1. **Baseline.** Run the whole project once, with the report in the directory
   `php -r "echo sys_get_temp_dir();"` prints:

   ```bash
   vendor/bin/psalm --no-progress --output-format=count --report=<tmp>/psalm.json
   php scripts/summary.php <tmp>/psalm.json
   ```

   Its first line, `N issues (…) in M files`, picks the path. Before any edit, read and follow the phases of:
   - [references/cleanup.md](references/cleanup.md) when N is over 100 or M over 10, or for a request to
     clean up a codebase;
   - [references/strictness.md](references/strictness.md) for a request to lower `errorLevel`, reach
     level `1`, turn on a stricter option or tighten the types of code that already passes, or for the
     climb to level `1` that the user agreed to (see Gate).

   INFO issues are not minor: they are bugs and possible vulnerabilities that the `errorLevel` of
   `psalm.xml` only downgrades (`psalm --init` picks a lenient one for a messy project). Fix those of the
   files you change like errors.
2. **Fix** by the rules in [Fixing issues](#fixing-issues), rerunning Psalm on the files you changed.
3. **Gate.** Run the whole project after your last edit, with a second report (`<tmp>/psalm-after.json`)
   to compare with the first. Done when Psalm didn't fail (exit code `1`), the project has no issue that the
   first report didn't have, the files you changed have no issue left, INFO included, and every change to `psalm.xml`, the baseline or a `@psalm-suppress` in the
   diff, other than a lower `errorLevel` of an agreed climb, is one the user agreed to. Old issues in other
   files don't block a narrow task; a cleanup or a climb has its own gate.

   Then, if `errorLevel` isn't `1` or INFO issues are left elsewhere, say so in your summary, with the level
   and the count, and offer to bring the project to `errorLevel="1"`
   ([references/strictness.md](references/strictness.md)). Start that climb yourself only when the request
   is about Psalm, a cleanup or strictness; a narrow task doesn't grow into it unasked.

## Running

With the Psalm MCP tools (from the Psalm plugin of your agent, or `vendor/bin/psalm-mcp`), use them
for the steps below: `psalm_check` on the files you changed for the runs on single files, and without paths for a
full run; `psalm_inspect` for an inferred type; `psalm_references` for the uses of a symbol; `psalm_symbols`,
`psalm_members` and `psalm_implementations` to find a symbol, what a type offers and what overrides it; `psalm_trace`
for the steps of a taint issue; `psalm_explain` for an issue's documentation. `psalm_fix`, `psalm_rename` and
`psalm_move` return a diff: read it, then write it with `psalm_apply`. Setup for each agent: `docs/running_psalm/ai_agents.md`.

```bash
vendor/bin/psalm --no-progress --show-info=true --output-format=compact src/Foo.php src/Bar.php
```

- A run on single files is for iterating: only a full run reports unused code (`UnusedClass`,
  `PossiblyUnusedMethod`, …) and taint paths that cross files.
  `--no-taint-analysis` speeds up these runs; the final run goes without it.
- `--show-info=true` prints the INFO issues, which the command line hides by default (`psalm_check` and the JSON
  report have them).
- Exit code `0`: no errors, but INFO issues may be left. `2`: errors found, or a type
  coverage below the minimum. `1`: Psalm itself failed (bad config, crash): read the message, it says nothing
  about the code. `124`: the run stopped at its `--timeout`, and only the files it analysed were checked. Judge a
  run by its exit code, read straight after the command:
  `count` prints nothing on success, `compact` prints nothing too unless Psalm detects an AI agent (then it
  prints `0 issues`), both print nothing when PHP crashes, and a pipe such as `| tail` reports its own exit
  code instead.
- A mismatch on an array shape names the keys that fail after the message (`key 'period' is missing`,
  `offset 'id' expects int, string provided`): fix those keys instead of comparing the two shapes.
- Run by an agent, `compact` (and `console`) end with a result line (`3 issues`), then, when there are
  fixable issues, `[*] 2 fixable with --alter --issues=<types> (add --dry-run to preview)`. A `[*]` after an
  issue type marks an issue `--alter` can fix.
- Many issues: `--report=<tmp>/psalm.json` writes a JSON report next to the normal output, then
  `php scripts/summary.php <tmp>/psalm.json` prints counts per type and file; `--type=…`, `--file=…`,
  `--changed` narrow it down (see `--help`).
- `vendor/bin/psalm --explain=IssueType` prints the issue's documentation: what it means and how to fix it.
  It also takes a shortcode (`--explain=83`) and needs no `psalm.xml`.
- `SECURITY` lines come in the same run as type errors: taint findings (`Tainted*`, a source → sink path:
  [references/taint.md](references/taint.md)) and unsafe calls (`WeakHash`, `InsecureCookie`, …, fixed as
  `--explain` says).
- After changing `psalm.xml`, stubs or `composer.json`, add `--no-cache` once.
- Other output formats (`count`, `json-summary`, `by-issue-level`), cache and threads, `--stats`,
  `--show-info`, `--find-references-to`: [references/cli.md](references/cli.md).

## Fixing issues

Fix the place where the type comes from, not the line that reports it. When the cause is unclear, ask Psalm
for the inferred type with `psalm_inspect` or `@psalm-check-type` before editing: [references/debugging.md](references/debugging.md).

- **Outside data** (`json_decode`, `$_GET`, `unserialize`, DB rows, `file_get_contents`): narrow `mixed` with
  runtime checks (`is_array`, `is_string`, `isset`, `instanceof`) and throw on invalid input. Check array
  elements in place: after `isset($data['dsn']) && is_string($data['dsn'])`, `$data['dsn']` itself is a
  `string`, so no intermediate variable is needed. `@var` is an unchecked cast, meant for values whose type
  a library guarantees but Psalm can't see; outside data gets a check.
- **`null` / `false` results** (`find()`, `strpos`, `file_get_contents`, `preg_replace`, `json_encode`): handle
  them explicitly — throw, return early or use a default.
- **Tests** keep every assertion they make. Narrow with the test library's own assertions
  (`Assert::notNull()`, `assertIsString()`), which Psalm reads through `@psalm-assert`; an `if`/`throw`
  in their place weakens the test.
- **`list<T>`** after `array_filter`, `unset` or `array_diff`: the keys have gaps, wrap in `array_values()`.
- **Missing or loose types**: add native types first, then a docblock for what PHP can't express:
  `list<User>`, `array{sku: string, qty: int}`, `@template T`, `@psalm-assert`. Syntax and which tags take
  the `@psalm-` prefix, and where a docblock must sit to be read (above attributes):
  [references/annotations.md](references/annotations.md).
- **Unused code** (`Unused*`, `PossiblyUnused*`): decide per symbol. `@api` on the class is for code
  with a caller outside the analysed code — a framework, router, container config or the users of a
  library — and that caller should be visible somewhere (a config file, a docblock, an interface). A
  method or property of application code with no such caller is dead code: delete it. When a deletion
  reaches a constructor parameter or a field filled from the database or config, name it in your summary
  so the user can keep it. In a library, propose `markAllNonInternalCodeAsApi="true"` in `psalm.xml`
  instead of `@api` on every class: it covers every class not marked `@internal`. `ClassMustBeFinal` is the
  same decision, and that option leaves it alone: `@api` on a class others may extend, such as a library's
  public classes; `final` otherwise.
- **SECURITY**: fix the data flow — bound parameters for SQL, `htmlspecialchars()` for HTML,
  `escapeshellarg()` for shell. Psalm can't follow every check: after one it can't see (a path resolved
  and kept inside a directory that isn't a literal string, a project's own escaping function), declare it with
  `@psalm-taint-escape` for exactly the taint kinds the check removes. Output of command-line code:
  `@psalm-cli-only`. More sinks and sanitisers: [references/taint.md](references/taint.md).
- **Suppression is the user's call.** `@psalm-suppress`, `issueHandlers`, a higher `errorLevel`,
  `runTaintAnalysis="false"` and baseline changes hide issues; propose one with the reason and wait for a yes
  unless the user already asked for it. Scope an agreed suppression to one statement:
  `/** @psalm-suppress IssueType reason */`.
- **Many mechanical issues** (`MissingReturnType`, `MissingParamType`, `UnusedVariable`, …): Psalter fixes
  them. See [references/fixing.md](references/fixing.md), which also covers baselines.

## When stuck

- A wrong or `mixed` type you can't place, a crash or a hang: [references/debugging.md](references/debugging.md).
- A class, function or extension Psalm doesn't know (`UndefinedClass` for code that exists, `mixed` from an
  extension): code Psalm should know but not check goes in `<extraFiles>`; stubs, plugins and `ext-*` in
  [references/config.md](references/config.md).
- Psalm looks wrong: [references/bug-report.md](references/bug-report.md). A repro leaves the machine
  (`scripts/sandbox.php` uploads it to psalm.dev, the bug report is public): anonymize it, and upload it only
  after the user agrees.
