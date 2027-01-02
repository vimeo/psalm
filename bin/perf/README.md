# Psalm perf and issue-diff harness

Every non-draft PR to `master` or `6.x` that changes more than docs, tests or CI (changes to `perf.yml` count) runs Psalm on a pinned corpus of real projects (`corpus.yml`) with the merge-base (base) and the PR head (head) side by side on the same runner, and reports peak memory, peak RSS (informational), wall time, weighted issues and the exact issues added or removed (job summary and the `perf-report` artifact).

It measures when the PR is opened, reopened or marked ready for review. Later pushes are measured only while the PR has the `performances` label, and adding the label measures the current head.

- ❌ fail (only this fails the check): Psalm memory more than 5 % above base (not when the PR changes `composer.json`); head timed out or ran out of memory while base used less than half of that limit; any other head crash.
- ⚠️ warn: a timeout or memory crash with base already above half of the limit, wall time of a project more than 10 % above base after a re-run, wall time summed over the compared projects more than 5 % above base (neither when the PR changes `composer.json`), a missing or invalid result, a setup failure, or 💥 (base crashed or timed out, so the project is not comparable).
- ✅ pass: otherwise. Weighted issues never change the verdict.

Two projects are applications, `pixelfed` (Laravel) and `part-db` (Symfony), and run with the plugins Psalm bundles. A PR that changes nothing in the libraries can still change what users of those plugins see. A base older than a plugin release may crash in the plugin. The application is then reported as not comparable until the PR merges `master`.

Every issue location in the report (`file:line`) links to that line of the project's repository at the pinned `ref`.

An issue removed and added at the same file, line and column is listed under **Changed in place**: its locations, then a `diff` block with the old message on a `-` line, the new one on a `+` line, the text both share trimmed alike, namespaces dropped when the short name is unambiguous. The same change in several files is one hunk, and `{self}` then stands for the class named after each file:

`src/Symfony/Component/Config/Definition/Builder/BooleanNodeDefinition.php:40` · `src/Symfony/Component/Config/Definition/Builder/EnumNodeDefinition.php:73` · … and 4 more

```diff
@@ 6 places PossiblyInvalidArgument @@
- …possibly different type NodeInterface|(TParent:{self} as NodeParentInterface|null) provided
+ …possibly different type NodeInterface|(TParent:VariableNodeDefinition as NodeParentInterface|null) provided
```

The report has a collapsed **Hot files** block, only when some project has a file whose analysis CPU grew by at least 0.2 s and 20 % from base to head: up to 10 such files per project, with the CPU of the scan stages, analysis.files and taint, taken from the first run of each side. It is informational and never changes the verdict. Below it, one line per reason lists the projects that have no profile, and so no hot files, caps or work (an old merge-base or a 6.x PR without `--debug-performance[=PATH]`, a missing or invalid profile).

A collapsed **Caps** block follows when the profiles have `caps` and some count changed from base (or base did not count them): for each threshold that cuts an analysis short (docs/running_psalm/performance.md), how many times each project reached it, base → head. Each one is a place where Psalm knows less. The title counts the caps whose count changed from base, and they come first. It is informational too.

A collapsed **Work** block comes last, when the profiles have `work`: how many statements and expressions the analysis went through, how many passes over functions and loop bodies, `Context` clones, reconciliations and union combinations (docs/running_psalm/performance.md), summed over the projects, base → head, with the projects where each count changed most. Unlike times, these counts are the same in every run of the same code, so any change comes from the PR, even when the timings are lost in the noise. When no count changed, a single line says so. It is informational too.

The profiles of both sides are in the `perf-report` artifact (`profiles/<project>.base.json` and `.head.json`); open them at https://psalm.dev/profile/.

Base and head run side by side (`--threads=1` each), so both see the same runner load and a job takes one analysis per round, not two. Their memory adds up on the runner: drupal, the largest, needs about 12 GB for both sides. If the kernel kills either side out of memory, both run again one after the other, and those runs are judged.

The measured runs are profiled with `--debug-performance=PATH`, which adds the same small CPU and memory cost to both sides. If either side does not support the option, or the PR changes `src/Psalm/Internal/Perf`, neither side is profiled.

The sticky PR comment is posted by `perf-comment.yml` (`workflow_run`), which GitHub only runs from the default branch: until this lands on `master`, `6.x` PRs get the job summary and the check but no comment.

Run it manually for a PR with `gh workflow run Perf -f pr=<number>` (only works once the workflow is on the default branch).

Add or bump a project: edit `corpus.yml` (the header lists every field; pin `ref` to a commit SHA) and add it to exactly one job. The harness drops the project's `require-dev` before `composer update`.

To add an application, set `library_plugins: true` and `composer: false`, and drop `require-dev` and install from its lock file in `before_install`. A Laravel application must lock the major version of `symfony/console` that Psalm installs. Then look for `Laravel plugin:` warnings in the log of the run, because a failed boot only degrades the analysis.

Run one job locally (needs `yq`, `jq`, `gtimeout` on macOS; both checkouts need `composer install --no-dev`, base and head may be the same directory):

```bash
bin/perf/run-shard.sh --job small --base ../psalm-base --head "$PWD" --base-sha "$(git -C ../psalm-base rev-parse HEAD)" --head-sha "$(git rev-parse HEAD)" --out /tmp/perf-out --work /tmp/perf-work
```
