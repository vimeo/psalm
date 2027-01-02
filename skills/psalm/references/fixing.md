# Psalter, suppressions and baselines

## Psalter

`vendor/bin/psalter`, or `vendor/bin/psalm --alter`, rewrites code to fix a set of issues.
`vendor/bin/psalter --list-supported-issues` lists them, `docs/manipulating_code/fixing.md` shows most fixes, and
those that only run when named, such as `MissingPureAnnotation`. With MCP,
`psalm_fix` returns the diff, and `psalm_apply` writes it; it doesn't fix the issues of plugins.

```bash
vendor/bin/psalter --issues=MissingReturnType,MissingParamType --dry-run src/Foo.php
```

1. Read the diff (exit code `2` means it would change files, not that it failed), then run it without `--dry-run`.
2. Rerun Psalm on the same files.
3. `LooseEqualityComparison`: don't add `--safe-types=false`. It makes Psalter trust docblocks, and where one is wrong,
   `===` changes what the code does.
4. Review types taken from usage, such as `MissingParamType`: they describe how the code is called today, not the intent.
5. Before a fix that deletes code (`UnusedMethod`, `PossiblyUnusedMethod`, …), check that the symbol has no caller
   outside the analysed code.

Moving and renaming: `psalm_rename` or `psalm_move`, then `psalm_apply`, or `vendor/bin/psalm-refactor --dry-run`
(`docs/manipulating_code/refactoring.md`).

## Order of fixes

Take the first one that applies:

1. Fix the code.
2. Teach Psalm what it can't see: a stub, the framework's plugin, `ext-*` in `composer.json`, `@api`
   ([config.md](config.md)).
3. A suppression the user agreed to, the narrowest that covers the case. From narrowest to widest: on one
   statement, `/** @psalm-suppress PossiblyNullReference reason */`; on a function or class docblock; `issueHandlers` in
   `psalm.xml`, scoped to a directory, a file or a `referencedClass`, `referencedMethod` and the like; a baseline.
   Syntax: `docs/running_psalm/dealing_with_code_issues.md`.

Suppressing an `Unused*` issue silences the report only; code reachable only through that symbol is still reported.

## Baseline

A baseline records the current errors so that only new ones fail the run.

- `--set-baseline=psalm-baseline.xml` writes it again with the current errors, new problems included: only when the
  user asks. It leaves out the `<unsuppressibleIssues>` without
  `allowBaseline="true"`.
- `--update-baseline` only removes the entries that are fixed (`UnusedBaselineEntry`): safe after fixing code. It renames
  the `InvalidReturnStatement` and `InvalidReturnType` entries now reported as `PossiblyInvalidReturn*`, which they cover.
- `--ignore-baseline` shows every issue.
