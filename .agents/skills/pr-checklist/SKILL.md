---
name: pr-checklist
description: Use when picking a vimeo/psalm issue to work on, writing its fix or tests, before every push that opens or updates a pull request, before applying a fix suggested by a reviewer or Bugbot, and before posting a claim on an issue or PR.
metadata:
  internal: "true"
---

# Checklist for pull requests

What reviews of vimeo/psalm PRs ask for again and again, on top of AGENTS.md. Run the section
that matches the step; every item that applies to the diff gets a test or a probe.

## 1. Before writing code

- **Never compete with another contributor's PR**, even with a better fix or when theirs is a
  draft or old: only a maintainer hands an issue over. Run
  `bash .agents/skills/pr-checklist/scripts/other-pr.sh <issue>...` before the worktree **and** again
  right before opening the PR.
  - Exit `1`: an issue is taken (or you already have a PR for it). `2`: not checked, so don't
    open the PR.
  - A list of candidate issues is a snapshot, not the check.
  - Also read the issue comments for a claim ("I'll take this"): the script sees neither those
    nor a PR that never names the issue.
- **Search your own PRs by file and method**, not only by issue number, to avoid duplicates.
- **Read the whole issue thread** before designing: a maintainer's verdict may be far down.
- **Make sure it is a bug to fix:** the documented syntax doesn't already work, maintainers don't
  consider it intended, and the same approach wasn't refused before
  (`gh pr list --repo vimeo/psalm --state all --search "<symbol or stub>"`).

## 2. The change

**The most repeated review remark:** the fix is right for the reported case but treats something
*conditional* as unconditional, which gives a false negative.

1. **Skipped path:** the right of `&&`, `||`, `?:`, `??`; a branch that is not taken.
2. **Early exit:** `return`, `break`, `continue`, `throw`, `exit` in a branch.
3. **Alias or other spelling:** `self`/`static`/`parent`, a named class, a redeclared property, a
   trait alias, a class-string.
4. **Override:** the class (or an outer trait) overrides the member being followed.
5. **Invalidation:** a later write, `unset()`, an impure call, a reference.
6. **Call and declaration forms:** variadic, by-reference, first-class callable, trait, nested,
   named and unpacked arguments. Find an argument by parameter name, not by `getArgs()[N]` alone.
7. **Real projects:** the second most common remark is a new issue in the perf report. Probe with a
   class that *uses* the trait or extends the base, not only with the declaring file.

For a changed check, reconciler or comparator, compare these shapes with master: `mixed` and a
union containing it; unbounded, bounded and nested templates; a union of literals; sealed, unsealed
and optional-key shapes; every member removed (must be `never`).

More traps (analysis flow, types, narrowing, new issue types, public API):
[references/review-lessons.md](references/review-lessons.md). Read the sections for the area you
touch.

## 3. Tests

On top of AGENTS.md "Tests":

- Never pin a wrong result: a valid case runs in PHP, and an asserted narrowing is true for every
  value of the input type.
- The fixture must tell the right answer from the likely wrong one: if resolving `parent` to the
  using class gives the same result, redeclare the member there.
- `error_message` is matched literally between `\b` anchors: a text that ends in `>`, `}` or `)`
  never matches.
- A test of "can be null/false" needs its own test method: `TestConfig` ignores internal nullable
  and falsable issues.
- No byte offsets: they move with CRLF line endings on Windows.

## 4. Before pushing

- `vendor/bin/phpcs` on the changed files, by exit code, and one full self-analysis after the last
  edit of `src/` or `tests/` (`bash .agents/skills/psalm-repro/scripts/self-analysis.sh`). Chain them
  to the push with `&&`, not `;`.
- Run every case the PR added or changed, one at a time. A case that runs nothing
  ("No tests executed!") was not checked.
- **After merging master, read `git diff origin/master -- src tests`:** a textually clean merge can
  duplicate a line or method, drop a test or `use`, or leave a suppression unused.
- `git status --short` before committing; stage explicit paths, so scratch files stay out.
- Title and description match the final diff (skill `pr-description`).
- To open the PR: `bash .agents/skills/pr-checklist/scripts/open-pr.sh <worktree> "<title>"
  <body-file>`. It runs `other-pr.sh`, pushes to your fork and creates the PR; `DRY_RUN=1` stops
  before the push. When it fails, show its output to your user instead of doing its steps by hand.
- **Open it ready for review, not as a draft:** the perf report and Bugbot don't run on drafts.

## 5. After pushing

- **Account for every added and removed issue of the perf report** of the current head. A removed
  issue may be a lost detection.
- Bugbot: skill `bugbot-review`.
- **A suggested fix is a hypothesis**, also a maintainer's or Bugbot's: test it before applying.

## 6. Claims on issues and pull requests

- **Every sentence is proven by a run before it is posted.** A cause, a "works with X" or "is
  accepted" needs its own probe on the commit named in the comment. If something can't be proven,
  leave it out or label it as unverified, and say what was not run.
- **When an issue still reproduces, find the cause** before reporting: shrink the snippet, vary one
  thing at a time, trace the code path and name the function that decides.
- Before saying "can't reproduce", see skill `psalm-repro`.
- `Fixes #N` only when every snippet of the issue is fixed; otherwise `Refs #N`.
