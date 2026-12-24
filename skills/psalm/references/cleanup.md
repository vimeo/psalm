# Large cleanups

For hundreds of issues, a whole-codebase cleanup or lowering `errorLevel`. The main agent keeps only the report
and one verdict line per file; each file is fixed by a subagent that reads that file and its issues and
nothing else.

## Phase 0 — Resolve the commands

Subagents may start in a shell where `php` is missing or points elsewhere. Resolve both commands once and use
the absolute forms everywhere, subagents included:

```bash
php -r "echo PHP_BINARY;"          # <php>, e.g. /usr/bin/php or C:\php\php.exe
<php> vendor/bin/psalm --version   # <psalm> = "<php> vendor/bin/psalm", or the PHAR path
```

`<report>` is a JSON report path outside the repository, in the directory `<php> -r "echo sys_get_temp_dir();"`
prints: a shell's `/tmp` can be a path that PHP doesn't see. `<first-report>` is a second path there, which only
Phase 1 writes. After each run, read Psalm's exit code before the report: after a `1`, the file is the one of an
earlier run.

## Phase 1 — Baseline and scope (ask first)

```bash
<psalm> --no-progress --output-format=count --report=<first-report>
<php> scripts/summary.php <first-report> --limit=40
```

Show the user the counts per type and the files with the most issues, then ask how far to go and wait for
the answer:

- **Everything**: every issue in every file.
- **Part**: issue types (`--type=…`) or directories (`--file=…`) the user picks.
- **Report only**: stop here.

Skip the question only when the request already says it. Name the decisions the cleanup can't make alone,
so the user can answer them up front: suppressions, a baseline, deleting public code.

## Phase 2 — Fix, one file per subagent, in sequence

Fix what Psalter can first ([fixing.md](fixing.md)), for the issue types and paths of the agreed scope only, except the fixes that delete code (`Unused*`, `PossiblyUnused*`) and
`ClassMustBeFinal`, which need a decision per symbol. Then write `<report>`:
`<psalm> --no-progress --output-format=count --report=<report>`.

The files that still have issues go to
subagents: each file the main agent reads and each edit it makes stays in its context for every later turn, so a long
cleanup done inline costs more. A few trivial leftovers are cheaper to fix yourself.

Repeat until no in-scope issue is left:

1. Pick the in-scope file with the most issues from the current report.
2. List its issues: `<php> scripts/summary.php <report> --file=<path> --snippets --limit=200`.
3. Spawn **one** subagent with [subagent-fix-prompt.md](subagent-fix-prompt.md), every placeholder
   filled, the rest verbatim. Wait for its verdict.
4. Write `<report>` again; Psalm's cache keeps the rerun short.

One subagent at a time, and one file per subagent. A fixed return type removes issues in its callers and can
add new ones elsewhere, so the next file is picked from a fresh report; parallel subagents would edit against
stale results, and parallel Psalm runs compete for memory. Parallel work needs one git worktree per subagent.

Collect the `needs-decision` items from the verdicts and keep going with the other files.

Without a tool to spawn subagents, run the same loop yourself: per file, read only its `summary.php --file`
listing and the lines around each issue, never the whole report or the whole file.

## Phase 3 — Gate

```bash
<psalm> --no-progress --no-cache --output-format=count --report=<report>
<php> scripts/summary.php <report>
```

Done when Psalm didn't fail, the report has no issue left in the agreed scope other than the `needs-decision` items, and
there is no issue outside the scope, in the edited files too, that `<first-report>` didn't have. The exit code is that of the whole project, not of
the scope. Report to the user: issues fixed per type (first report minus now), the `needs-decision` items with each
subagent's proposal, and every deleted public member.
