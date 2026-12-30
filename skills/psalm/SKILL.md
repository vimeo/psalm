---
name: psalm
description: Use when running Psalm, fixing its ERROR or SECURITY (taint) issues, writing Psalm type annotations (generics, array shapes, assertions), editing psalm.xml, or checking whether a Psalm result is a bug.
---

# Psalm

For the Psalm version this skill ships with. `scripts/…` and `references/…` are relative to this directory,
`docs/…` to the Psalm package, usually `vendor/vimeo/psalm/` (online: https://psalm.dev/llms.txt).

A question about an issue, an annotation or an option needs no run of the project: `vendor/bin/psalm
--explain=IssueType` (or `--explain=83`) prints the documentation of an issue, `--help` every option.

## Rules

- **INFO issues are bugs** that the `errorLevel` of `psalm.xml` only downgrades. Fix those of the files you
  change like errors.
- **The goal is `errorLevel="1"`.** Start lowering it unasked only when the request is about a cleanup, strictness or
  Psalm itself; after a narrow task, offer it (step 4).
- **Hiding an issue is the user's call:** `@psalm-suppress`, `issueHandlers`, a higher `errorLevel`,
  `runTaintAnalysis="false"`, baseline changes. Unless the user already asked for it, propose it with the reason
  and wait for a yes. Scope it to one statement: `/** @psalm-suppress IssueType reason */`.
- **Code leaves the machine only after a yes:** `scripts/sandbox.php` uploads a file to psalm.dev, and a bug
  report is public.

## Workflow

With the Psalm MCP tools, use `psalm_check` with `paths` for the runs on single files. The reports of steps 1 and 3 come
from the command line; if you can't run it, compare the issues `psalm_check` returns without
`paths`, or the JSON reports that long results link to.

When `composer.json` has a script running Psalm, use it for `vendor/bin/psalm`, with arguments after `--`:
`composer psalm -- --show-info=true src/Foo.php`.

1. **First report.** Run the whole project once, with the report in the directory
   `php -r "echo sys_get_temp_dir();"` prints:

   ```bash
   vendor/bin/psalm --no-progress --output-format=count --report=<tmp>/psalm.json
   php scripts/summary.php <tmp>/psalm.json
   ```

   It prints `N issues (…) in M files` and the counts; `--type=…`, `--file=…` and `--changed` list the issues.
   Before any edit, read and follow:
   - [references/cleanup.md](references/cleanup.md) for a request to clean up a codebase, or to fix more than
     100 issues or 10 files;
   - [references/strictness.md](references/strictness.md) to lower `errorLevel`, turn on a stricter option or
     tighten types that already pass.
2. **Fix** by [Fixing issues](#fixing-issues), checking the files you changed:

   ```bash
   vendor/bin/psalm --no-progress --show-info=true --output-format=compact src/Foo.php src/Bar.php
   ```

3. **Gate.** Run the whole project after your last edit, with a second report (`<tmp>/psalm-after.json`): only a
   full run reports unused code and all taint paths. Done when Psalm didn't fail, the project has no
   issue that the first report didn't have, the files you changed have no issue left, INFO included (those of an
   existing baseline can stay), and the user agreed to every change that hides an issue. Old issues in other files
   don't block a narrow task. A cleanup or a climb to a stricter level has the gate of its reference instead.
4. **Summary.** If `errorLevel` isn't `1` or INFO issues are left, end your summary with the level, their count and an
   offer to bring the project to `errorLevel="1"`.

Reading a run:

- Exit code `0`: no errors, but INFO issues may be left. `2`: errors, or a type coverage below the minimum. `1`:
  Psalm itself failed, which says nothing about the code. `124`: the run stopped at its `--timeout`, and only the
  files it analysed were checked. Read it straight after the command: a pipe such as
  `| tail` reports its own, and empty output can be a clean run or a crash.
- The command line hides INFO issues without `--show-info=true`; `psalm_check` and the JSON report have them. The
  command line also shows the issues of the baseline as INFO, which `psalm_check` leaves out.
- After changing `psalm.xml`, stubs or `composer.json`, add `--no-cache` once.
- Output formats, speed, type coverage: [references/cli.md](references/cli.md).

## Fixing issues

Fix the place where the type comes from, not the line that reports it. When the cause is unclear, ask Psalm for the
inferred type with `psalm_inspect` or `@psalm-check-type` first: [references/debugging.md](references/debugging.md).

- **Outside data** (`json_decode`, `$_GET`, DB rows, files): narrow `mixed` with runtime checks and throw on invalid
  input. A check narrows the element in place: after `isset($data['dsn']) && is_string($data['dsn'])`,
  `$data['dsn']` is a `string`. `@var` is an unchecked cast, only for a type a library guarantees but Psalm can't see.
- **`null` / `false` results**: throw, return early or use a default.
- **Tests** keep every assertion. Narrow with the test library's own (`assertIsString()`, `Assert::notNull()`), not
  with an `if`/`throw`.
- **`list<T>`** after `array_filter`, `unset` or `array_diff`: the keys have gaps, wrap in `array_values()`.
- **Missing or loose types**: native types first, then a docblock for what PHP can't express (`list<User>`,
  `array{sku: string, qty: int}`, `@template T`), above the attributes, one tag per line:
  [references/annotations.md](references/annotations.md).
- **Unused code** (`Unused*`, `PossiblyUnused*`): `@api` on the class is for code with a caller outside the analysed
  code (a framework, a router, a container, the users of a library), which should be visible somewhere. Application
  code without one is dead: delete it, and name in your summary a deletion that reaches a constructor parameter or a
  field filled from the database or config. In a library, propose `markAllNonInternalCodeAsApi="true"` instead of
  `@api` on every class. `ClassMustBeFinal`: `@api` on a class others may extend, `final` otherwise.
- **SECURITY**: fix the data flow: bound parameters for SQL, `htmlspecialchars()` for HTML, `escapeshellarg()` for
  shell, else as `--explain` says. Declare a check Psalm can't follow with `@psalm-taint-escape`, for exactly the taint
  kinds it removes: [references/taint.md](references/taint.md).
- **`XmlExternalEntity`**: remove `LIBXML_NOENT` and `LIBXML_DTDLOAD` from XML parser calls.
  With `XMLReader`, also leave `XMLReader::SUBST_ENTITIES` and `XMLReader::LOADDTD` disabled.
- **Mechanical issues** (`MissingReturnType`, `UnusedVariable`, …): `psalm_fix` or Psalter, after reading the diff:
  [references/fixing.md](references/fixing.md), also for suppressions and baselines.

## When stuck

- A wrong or `mixed` type, a crash, a hang: [references/debugging.md](references/debugging.md).
- A class, function or extension Psalm doesn't know (`UndefinedClass` for code that exists), or another change of
  `psalm.xml`: [references/config.md](references/config.md).
- Psalm looks wrong: [references/bug-report.md](references/bug-report.md).
