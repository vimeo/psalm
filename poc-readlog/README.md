# PoC: reads at the storage providers, per analysed file

Base 543dbcb02e. Corpus: composer/composer 2.10.3, `src` only (309 files), copied from the perf sandbox, `composer install --no-dev`.
PHP 8.5.14, macOS arm64, `--threads=1 --memory-limit=4G`, one Psalm process at a time under `lockf -k /tmp/psalm-self-analysis.lock`.

## Switches

- `PSALM_READLOG=<file>`: record which class-like and file storages each analysed file fetches from the providers
  (`c:<class>`, `!c:<missing class>`, `f:<file>`), dump JSON at the end of the run.
- `PSALM_READLOG_REVERSE=1`: analyse the files in reverse path order.
- `PSALM_READLOG_TRACE='<unit basename>|<key>'`: call stack of the first such read, in `<file>.trace`.

## Commands

```bash
cd /tmp/arch-psalm8-fable/composer
P="php $POC/psalm --threads=1 --memory-limit=4G --no-progress --output-format=compact"
PSALM_READLOG=../reads-index.json $P -c psalm-poc.xml --record-references      # reads and the reference index
PSALM_READLOG= $P -c psalm-poc.xml --no-cache                                   # off, 3 times
PSALM_READLOG=../reads-fwd.json $P -c psalm-poc.xml --no-cache                  # on, 3 times
PSALM_READLOG=../reads-rev.json PSALM_READLOG_REVERSE=1 $P -c psalm-poc.xml --no-cache
# the same two with psalm-poc-notaint.xml (runTaintAnalysis="false")
php analyze.php ../reads-index.json; php order.php ../reads-fwd.json ../reads-rev.json; php ghost.php
```

## Results (2026-12-22)

| Measure | Result |
|---|---|
| CPU, recording off, 3 runs | 12.49, 12.94, 12.96 s (mean 12.80) |
| CPU, recording on, 3 runs | 12.92, 13.42, 13.19 s (mean 13.18): +3.0 %, with a spread of 3.6 % between equal runs |
| Peak RSS off / on | 363 / 364 to 366 MB |
| Provider calls during analysis | 3,217,794 |
| Distinct (file, key) pairs | 10,122 (0.46 MB as strings, 0.04 MB as 4-byte ids) |
| Keys per file | p50 18, p90 73, max 262; missing classes per file: mean 1.0, max 10 |
| Files reading a class of project file G | p50 6 (2 %), p90 36 (12 %), max 131 (42 %) |
| The same, with the files inheriting from G | p50 6, p90 37 (12 %), max 149 (48 %), mean 14.6 |
| `ReferenceIndex::getDependents(G)` | p50 3, p90 24, max 137, mean 9.7 |
| Pairs (G, reading file) the index has no path to | 1,529 of 4,157 (37 %); 209 of 309 files have such a reader |
| Pairs the index names without a read of a class of G or its inheritors | 207 |
| Forward against reverse order, taint on | read sets differ for 109 of 309 files (35 %), 1,278 of 10,720 pairs (11.9 %); issues identical |
| Cause (trace) | `ArgumentAnalyzer::getDispatchNodes()`: the first virtual call adds the dispatch to the overrides, later calls reuse it |
| Forward against reverse order, taint off | 2 of 309 files, 3 of 8,624 pairs; one cause: `TypeExpander::expand()` to `TypeCombiner::combineDeclared()` (memo) |
| Parts table of the populated world (532 scanned files, 740 class-likes) | `StorageFingerprint::getSignature()` + xxh128: 276 to 282 ms; `serialize()` + xxh128 of every class-like storage: 103 to 107 ms |
| World digest, cold against warm cache | differ: 740 against 739 class-likes (`ValueError`), reports identical. Cause not investigated |
| `__get` on a storage whose properties are unset (ghost) | 184 ns against 14.5 ns for three property reads (12.7 times); reads, `isset()` on an element and a write through it work |

## The read no reference leads to (`iface/`)

`F::run()` passes `$a->getB()` to a parameter of type `I`; `B implements I`; `F.php` never names `B`.

```bash
cd iface && PSALM_READLOG=/tmp/iface.json php $POC/psalm --threads=1 --record-references --no-progress
```

- Reads of `F.php`: `c:app\f c:app\i c:app\a c:app\b` and the file storages of `F.php` and `A.php`.
- Reference index: `B.php` is referenced by `A.php` only; `F.php` is a dependent of `A.php` and `I.php`, not of `B.php`.
