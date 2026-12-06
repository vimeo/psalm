# Traps found in reviews

Each entry is a rule and, in brackets, the PR where it came up.

## Analysis flow

- Analyse an expression once: a second pass applies `$i++` twice and repeats issues. Use
  `NodeDataProvider::markEvaluated()` / `unmarkEvaluated()` or the context from before the condition
  (#12665, #12792).
- Per-node state in the AST survives re-analysis (traits once per using class, loops, templates):
  reset attributes at the start of the analyzer that owns the node (#12753).
- New state on `Context` needs a rule for every construct: copied into branches, merged back,
  invalidated in `if`, loops, `switch`, `try`, ternary, `match`, `&&`/`||`/`??` (#13693).
- State restored after one construct has to be restored in its siblings, and only what the current
  construct added (#13293).
- A flag set for one operand must not stay in the scope: use the variable after the construct to
  check (#13286). Before adding a flag, look for an existing one only the right consumer reads.
- A branch context starts as a copy of the outer one: compare with the outer value before concluding
  "assigned in this branch".
- `break 2` / `continue 2` are recorded on the innermost scope only: scan the AST with a depth
  counter (#13205). A `break` inside a `switch` is not a loop break (#13089).
- Collect a fact where the path is known (at the `throw`), not where it is created (#13122).
- Code that models some expression kinds treats the rest as "may not run" (#13361).
- A synthetic node (a fake call built by an analyzer) needs a marker, or a rule for real code stops
  its analysis (#12767).
- Narrow, never widen, what an earlier pass already set (#13361).
- Changing a shared analyzer: grep its users first. `TernaryAnalyzer` also analyses `match` and
  `??`. A fix in `AtomicMethodCallAnalyzer` has twins for static calls, `new` and fetches (#13040).
- Hot paths: no allocation per iteration; code run per changed variable per variable in scope needs a
  cheap early exit (#13344).

## Narrowing and clauses

- An assertion must be equivalent to its condition: its negation is applied to the `else` branch
  (`strlen($s) === 3` must not assert non-empty).
- Drop all clauses of a formula or none: removing some from the left of `||` makes the negation
  stronger than the truth. Test `(A && B) || C` (#13361). Check the common idioms too
  (`$s === null || ($s = trim($s)) === ''`).
- Don't give one expression another's variable id (`$a?->b` as `$a->b`) (#13409).
- Separating two ids (`static::$x`, `self::$x`) needs alias-aware invalidation (#13364).
- Don't add an explicit negation where a polarity flag already negates (#13124).
- "Narrower on master" can be unsound: run the reduced shape on master before restoring it.
- Be conservative with "impossible": stubs, reflected classes and `MethodExistenceProvider` can be
  wrong at runtime (#12730).

## Types

- A rebuilt type keeps the right `from_docblock`, `parent_nodes`, intersection types and type
  arguments (#14321, #14579).
- A union with `mixed` is `mixed`; a combiner must ignore the part that is already `mixed` (#12744).
- A new member kept in a union breaks code that assumed it was absent; an emptied union becomes
  `never` explicitly (#12713, #12718).
- A flag on a whole union needs a test with a second alternative (`A<T>|B`).
- `Atomic::isIterable()` and similar are false for a `TTemplateParam`: look at its bound (#13127).
- Compare types by `getId()`, not identity or location; compare type arguments with the comparator,
  which respects variance (#12955).
- A template belongs to the type or method that declares it (#12818, #13108).
- Narrowing to a generic class keeps its type arguments (#12773).
- Put logic in the narrowest predicate that owns the question (`canBeIdentical()`, not general
  containment, which also drives overload resolution) (#12949).
- Don't widen an invalid input to hide it: report what PHP rejects (#13313).
- A variadic parameter stands for every argument it covers (#13095).

## Classes, traits, names

- The analysed PHP version is not the running one: no `defined()`, `constant()` or reflection of
  the host, and version-gate what differs (#13200, #14359).
- Scan-time inference only sees what is scanned so far (#14325).
- A trait method's `MethodStorage` is shared by all using classes: per-class state goes on the class
  storage. The ground truth for a trait case is the same code written in the class.
- Traits are imported before the parent (#13084).
- Resolve the *called* method (it may be a trait alias) with `getDeclaringMethodId()`; skip trait
  methods the class overrides (#12673, #13319).
- `self` in a closure is its scope, not the caller's class (#13301).
- Function ids keep the call-site casing: use `strtolower()` for keys.
- A check keyed on a class name: test it unqualified inside a namespace, with `\` and other case.

## Design and scope

- A stricter check that flags a common pattern goes behind a flag with its own issue type, not
  `return false` (#13290).
- When a second false positive hits the same heuristic exemption, drop it and report only what is
  definitely wrong (#12623). An exemption names its evidence and what it does not cover (#13085).
- Fix sibling entry points of the same root cause (`elseif`, ternary, `switch`; string and array
  forms); pin what stays unfixed in a test.
- A helper with a copy elsewhere: make one public and delete the other.
- The diff holds only the fix. A new public method outside `Internal` is plugin API (#14352), and a
  new parameter on a public method fails the BC check.
- If the maintainers haven't settled the direction, ask one question naming the options.

## Generated and paired files

- Callmaps: edit `dictionaries/override/`, then run `bin/stubs/gen_callmap.php`
  (`docs/contributing/editing_callmaps.md`). Both the callmap and the extension stub may need the fix.
- A newly stubbed function loses its dictionary flow entries (#14521). `PropertyMap.php` is generated
  from `ManualPropertyMap.php`.
- A new return or params provider is registered in the provider **and** `PreloaderList.php`.
- A new issue type: the class (`SHORTCODE` unique against master and open PRs), `config.xsd`,
  `docs/running_psalm/issues.md`, `error_levels.md`, its docs page, `PreloaderList.php`, tests.
- Don't move or reword an issue that real-project baselines match: `test-with-real-projects` compares
  file, type and selected text. Messages can be load-bearing: `IssueBuffer` merges identical ones.

## Judging a new or lost issue

- Compare with the merge base, over the whole project: a file subset misses traits' users.
- A "new" issue may be a changed message on an old one, or the twin of one master already reports
  next to it (#12818).
- Reduce from the project file as of the report, trace types with `@psalm-trace`, and run the
  unchanged analogue on master before calling it a regression or a trade-off.
- A true positive in a real project turns `test-with-real-projects` red until its baseline is
  updated: say so in the PR (#13085).

## Crashes

- Reproduce with assertions on, as CI has them: `php -d zend.assertions=1 -d assert.exception=1`.
  A local `php.ini` with `zend.assertions=-1` silently skips every `assert()`.
