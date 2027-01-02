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

Measuring costs some CPU itself, from 0 to about 10 %; the upper end is reached with plugins. Without the option Psalm measures nothing and runs as fast as before.

## The profile

Times are integer microseconds (`_us`), sizes integer bytes (`_bytes`). Every `start_us` counts from `env.start_unix_ns`, the time the run started in nanoseconds since the Unix epoch.

|Key|Content|
|---|---|
|`env`|Psalm, PHP and OS versions, whether this is the process Psalm restarted (`restarted`; the restart itself happens before it and is not in the profile), extensions, thread counts, cache mode, the process id (`pid`), the names of the options given, and `traceparent` when the `TRACEPARENT` environment variable holds a valid W3C trace context|
|`totals`|Wall and CPU time, peak memory, file and issue counts|
|`stages`|The main process, stage by stage|
|`steps`|Finer parts of some stages, in the main process|
|`pools`|The pools of forked processes, with their workers: tasks, busy time, CPU time, memory growth, and for analysis pools the size of the results|
|`files`|One record per file scanned or analysed, with its time and how much it raised the memory peak|
|`hot`|The slowest statements and function-likes (`limit` of each, none under `min_us`), per place: the number of `passes` (a constructor is analysed twice), the own time (`self_us`) and the total with the functions analysed meanwhile (`wall_us`)|
|`hooks`|Time per handler of a plugin or of Psalm, and per hook|
|`plugins`|The time each plugin took to initialise|
|`counts`|Class-likes, functions, methods and files in memory|
|`parser`|Files parsed and parser cache hits, in all processes|
|`taint`|Size of the taint graph|
|`caps`|How many times each threshold that bounds the cost of an analysis was reached, in all processes, with the files where it was reached most (see below)|
|`work`|How many times the analysis did each kind of work, in all processes (see below)|

`schema` changes when a key is removed or changes its meaning.

The names of stages and steps and the keys `taint`, `parser`, `caps`, `work`, `peak_growth_bytes` and `storage` may change between releases.

### Caps

When an analysis would cost too much, Psalm cuts it short and knows less. Each `caps` entry is one such threshold:

|Name|Reached when|
|---|---|
|`algebra.simplify_cnf.too_many_clauses`|a formula has more than 20,000 clauses: it is dropped|
|`algebra.simplify_cnf.unknown_clauses`|a formula of more than 256 clauses has only clauses on unknown expressions: it is not simplified|
|`algebra.simplify_cnf.no_resolution_pass`|a formula has more than 256 clauses: `(A ∨ X) ∧ (¬A ∨ Y) ∧ (X ∨ Y)` is not simplified|
|`algebra.group_impossibilities.upper_bound`, `.complexity`|negating a formula would make more than 20,000 clauses: it is not negated|
|`algebra.combine_ored_clauses`|the two sides of an `\|\|` would make more than 20,000 pairs of clauses: it says nothing|
|`formula.expanded_ternary.condition_too_costly`|the ternaries and `match (true)` expressions in the condition of a ternary, outside of calls and closures, cost more than 255, where each costs 1 plus twice the cost of its own condition (8 ternaries each in the condition of the next): `$a ? $b : $c` is not read as `($a && $b) \|\| (!$a && $c)`|
|`if.too_many_clauses`|the condition of an `if` has more than 256 clauses: it says nothing|
|`loop.too_many_clauses_of_values`|more than 64 pairs of variables, one with a literal before a loop that may not run and one with a literal or defined after an iteration: what one says of the other after the loop is not known|
|`assignment.too_many_clauses`|the condition assigned to a variable, or its negation, has more than 256 clauses: the variable says nothing of it|
|`switch.too_many_negated_clauses`, `switch.too_many_case_clauses`|a `case` follows cases of 50 clauses or more, or adds its own to reach 50: they are not combined|
|`literals.combine.int`, `.string`, `.float`|a union reaches 512 literals of one kind: they become a non-literal type|
|`literals.bitwise`|a bitwise operation on literals has more than 512 results|
|`literals.cast_int_range`|a cast of a bounded int range of 128 values or more gives a non-literal type|
|`concat.literal_combinations`, `pow.combinations`|a concatenation or `**` of literals would give more than 64 results|
|`literal_string.length`|a literal string reaches `maxStringLength`|
|`shaped_array.size`, `match.chain`|an array, a `match` or the enum cases of `cases()` have more items than `maxShapedArraySize`|
|`shapes.disjoint`|a union has more array shapes than `maxDisjointShapes` (8 by default) to keep apart|
|`int_ranges.disjoint`|a union has more than 8 int ranges and literals with gaps between them: the smallest gaps are closed|
|`arithmetic.literal_results`|a `+`, `-` or `*` of literal ints gives more than 512 results: the literals of each operand are the range they span|
|`int_mask.literal_pairs`, `int_mask.literal_bits`|a bitwise operation has more than 256 pairs of literals, or a mask more than 9 bits|
|`callmap.unpacked_length_variants`|unpacked lists whose last items may be missing give more than 16 argument lists to match against the signatures of a builtin function: only the whole lists are matched|
|`array_assignment.key_values`, `property_names.literals`|an assignment has more than 8 possible keys, or a fetch more than 8 property names|
|`variable_use_graph.depth`|a variable's uses are more than 200 assignments away|
|`taint.*`|the taint resolution merges flows it would otherwise tell apart (`MAX_*` and `CONVERGENCE_LEVELS` in `TaintFlowResolution`)|
|`taint.closure_states`|a closure reaches more than 2,000 places of the graph, in different arrays or calls: calls of it in the other places are not found|
|`taint.closures_of_argument`|an argument may be passed to more than 32 closures, as the items of every collection to the callback of `map()`: it is followed into none of them|
|`parser.partial_reparse_size`, `parser.partial_reparse_changes`|the language server sees a changed file with an edit of 5,000 characters or more, 10 or more changes, or more than 500 lines removed or added: the file is reparsed whole|

### Work

Unlike times, these counts are the same in every run of the same code with the same options: compare them to see whether a change makes Psalm do more work, even when the timings are too noisy to tell. With several threads, each worker redoes some work the others did too, so the totals change with how the files are shared out: compare runs with `--threads=1`. A cache changes them too, since Psalm then analyses only the files that changed: add `--no-cache`.

|Name|Counts|
|---|---|
|`statements`|statements analysed, once per pass over them|
|`expressions`|expressions analysed, once per pass over them|
|`function_like.passes`|passes over the body of a function, method or closure|
|`loop.body_passes`|passes over the body of a loop|
|`context.clones`|copies of the analysis state (`Context`), made for branches, loops and closures|
|`reconciler.reconciliations`|times what a condition asserts was applied to the variables|
|`type.union_combinations`|unions combined into one|

## Privacy

Psalm sends nothing; the profile is a local file. It holds file paths as Psalm prints them in issues, class and method names, line numbers and versions, but no source code and no issue messages. Review it before you attach it to a public issue.

A run that does not finish writes no profile. `psalter`, `psalm-refactor` and the language server don't support the option.
