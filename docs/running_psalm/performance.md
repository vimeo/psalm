# Finding out why Psalm is slow

`--debug-performance` (short name: `--profile`) is Psalm's built-in self-profiling. It prints where a run spent its time and memory: stages, workers, the slowest files, the slowest statements and functions, and the time spent in plugin and provider handlers.

```bash
./vendor/bin/psalm --no-cache --debug-performance
```

`--debug-performance=PATH` also writes everything it measured to a JSON file, the performance profile:

```bash
./vendor/bin/psalm --no-cache --profile=psalm-perf.json
```

To see it as charts and tables, open the performance report at https://psalm.dev/profile/ and drop the profile on the page; the page reads it in your browser and sends it nowhere.

Use `--no-cache` to measure a cold run, and leave out `--debug`, which distorts the timings. Times per file are most reliable with `--threads=1`.

Measuring costs some CPU itself, from 0 to about 10 %; the upper end is reached with plugins. Without the option Psalm measures nothing and runs as fast as before. The option needs a 64-bit PHP.

## The profile

Times are integer microseconds (`_us`), sizes integer bytes (`_bytes`). Every `start_us` counts from `env.start_unix_ns`, the time the run started in nanoseconds since the Unix epoch.

|Key|Content|
|---|---|
|`env`|Psalm, PHP and OS versions, whether this is the process Psalm restarted (`restarted`; the restart itself happens before it and is not in the profile), extensions, thread counts, cache mode, the process id (`pid`), the names of the options given, and `traceparent` when the `TRACEPARENT` environment variable holds a valid W3C trace context|
|`totals`|Wall and CPU time, peak memory, file and issue counts|
|`stages`|The main process, stage by stage|
|`steps`|Finer parts of some stages, in the main process|
|`pools`|The pools of forked processes, with their workers: tasks, busy time, CPU time and memory growth (on PHP 8.1, which has no `memory_reset_peak_usage()`, the peak memory of a worker can include the peak it inherited from the main process)|
|`files`|One record per file scanned or analysed, with its time and how much it raised the memory peak|
|`hot`|The slowest statements and function-likes (`limit` of each, none under `min_us`), per place: the number of `passes` (a constructor is analysed twice), the own time (`self_us`) and the total with the functions analysed meanwhile (`wall_us`)|
|`hooks`|Time per handler of a plugin or of Psalm, and per hook|
|`plugins`|The time each plugin took to initialise|
|`counts`|Class-likes, functions, methods and files in memory|
|`parser`|Files parsed and parser cache hits, in all processes|
|`taint`|Size of the taint graph|
|`caps`|How many times each threshold that bounds the cost of an analysis was reached, in all processes, with the files where it was reached most (see below)|

`schema` changes when a key is removed or changes its meaning.

The names of stages and steps and the keys `taint`, `parser`, `caps`, `peak_growth_bytes` and `storage` may change between releases.

### Caps

When an analysis would cost too much, Psalm cuts it short and knows less. Each `caps` entry is one such threshold:

|Name|Reached when|
|---|---|
|`algebra.simplify_cnf.too_many_clauses`|a formula has more than 65,536 clauses: it is dropped|
|`algebra.simplify_cnf.unknown_clauses`|a formula of more than 50 clauses has only clauses on unknown expressions: it is not simplified|
|`algebra.simplify_cnf.no_resolution_pass`|a formula has 256 clauses or more: `(A ∨ X) ∧ (¬A ∨ Y) ∧ (X ∨ Y)` is not simplified|
|`algebra.group_impossibilities.upper_bound`, `.complexity`|negating a formula would make more than 20,000 clauses: it is not negated|
|`algebra.combine_ored_clauses`|a side of an `\|\|` has more than 60,000 clauses: it says nothing|
|`if.too_many_clauses`|the condition of an `if` or an `elseif` has more than 200 clauses: it says nothing|
|`elseif.too_many_clauses`|the conditions of an `if`/`elseif` chain reach 20,000 clauses: what holds after it is forgotten|
|`switch.too_many_negated_clauses`|the negations of the cases before a `case` have 50 clauses or more: they are left out of what is known where it starts|
|`switch.too_many_case_clauses`|what is known before a `case` and its condition have 50 clauses or more together: they are joined without being simplified|
|`literals.combine.int`, `.string`, `.float`|a union gets a literal of a kind it already has 500 of: they become a non-literal type|
|`literals.cast_int_range`|a cast of a bounded int range of more than 500 values gives a non-literal type|
|`concat.literal_combinations`|a concatenation of literals would give 64 results or more|
|`concat.nesting`|a concatenation is nested more than 100 deep: it is a `string`|
|`literal_string.length`|a literal string reaches `maxStringLength`|
|`shaped_array.size`|an array gets an item when it already has more than `maxShapedArraySize` items: it is not an array shape|
|`variable_use_graph.depth`|a variable's uses are more than 200 assignments away|
|`diff.too_many_files`, `parser.partial_reparse_size`, `parser.partial_reparse_changes`|in diff mode, which the `psalm` command of this version does not enable: more than 200 changed files, or a changed file is reparsed whole|

## Privacy

Psalm sends nothing; the profile is a local file. It holds file paths as Psalm prints them in issues, class and method names, line numbers and versions, but no source code and no issue messages. Review it before you attach it to a public issue.

A run that does not finish writes no profile. `psalter`, `psalm-refactor` and the language server don't support the option.
