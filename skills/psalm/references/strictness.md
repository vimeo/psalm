# Raising strictness

Lowering `errorLevel` by one, or turning on a stricter option ([Stricter options](#stricter-options)).
Which issue types each level adds: `docs/running_psalm/error_levels.md`. Go one level at a time; each level
is its own pass through the phases below. Tightening the types of code that already passes, with the level
unchanged: [Tightening passing types](#tightening-passing-types).

The goal is `1`. Once the climb is agreed or asked for, go on from level to level without asking again; only a higher
level, a suppression or a baseline is the user's call. The taint analysis can't follow a call on a `mixed` value; `Mixed*` issues
are reported at levels 1 and 2 by default (`reportMixedIssues`).

## Stricter options

`psalm.xml` attributes beyond `errorLevel` and their defaults. An option on by default is off only where
`psalm.xml` sets it to `"false"`; every option: `docs/running_psalm/configuration.md`.

| Attribute | Default |
|---|---|
| `strictBinaryOperands`, `disableSuppressAll`, `ensureOverrideAttribute`, `sealAllMethods`, `sealAllProperties`, `findUnusedCode`, `findUnusedBaselineEntry`, `findUnusedIssueHandlerSuppression` | on |
| `findUnusedPsalmSuppress`, `ensureArrayStringOffsetsExist`, `ensureArrayIntOffsetsExist`, `ensureStringOffsetsExist`, `strictNullableComparison`, `restrictReturnTypes`, `disallowLiteralKeysOnUnshapedArrays`, `checkForThrowsDocblock`, `reportMissingIterableValueType` | off |
| `reportMixedIssues` | on at `errorLevel` 1 and 2 |
| `findUnusedVariablesAndParams` | copies `findUnusedCode` |

The last row is the trap: `findUnusedCode="false"`, common in libraries, also turns unused variables and
parameters off at every level — set `findUnusedVariablesAndParams="true"` to keep them.

## Phase 0 — Facts

- Current level: `errorLevel` in `psalm.xml`; without the attribute it is `2`.
- Target PHP version: `phpVersion` in `psalm.xml`, else the lowest version the `php` requirement of
  `composer.json` allows, else its `config.platform.php`. Use it as
  `<phpv>` in every Psalter command: the native types Psalter adds must exist in that version.
- **Gate:** the current level passes (`0`, a baseline counts). If it doesn't, finish the current level first.

## Phase 1 — Preview

See the next level without touching `psalm.xml`; `--error-level` overrides the config for one run:

```bash
vendor/bin/psalm --no-progress --error-level=<N-1> --output-format=count --report=<report>
php scripts/summary.php <report> --limit=40
```

Show the counts, and go on. Ask only for:

- the decisions of Phase 2 that depend on the PHP version, such as a polyfill;
- an issue you can't fix without a suppression or a baseline (it hides the issue, see [fixing.md](fixing.md)).

More than 100 issues or issues in more than 10 files: run Phases 2 and 3 through
[cleanup.md](cleanup.md), with `--error-level=<N-1>` in its Psalm commands.

## Phase 2 — Automatic fixes

Psalter fixes part of what a level adds. Pass the types the report shows that
`vendor/bin/psalter --list-supported-issues` lists, leaving out the ones that need a decision:

```bash
vendor/bin/psalter --issues=MissingReturnType,MissingPropertyType,MissingClosureReturnType,InvalidReturnType,\
LessSpecificReturnType,MismatchingDocblockReturnType,RedundantCast,UnnecessaryVarAnnotation,LegacySyntax \
  --php-version=<phpv> --dry-run
vendor/bin/psalter --issues=LooseEqualityComparison --safe-types --php-version=<phpv> --dry-run
```

1. Read the diff (exit code `2` only means it would change files), then run it without `--dry-run`.
2. `--safe-types` keeps the `==` of docblock types, where `===` changes what the code does if the docblock is wrong.
   Replace those by hand after checking what the value really is.
3. `MissingParamType` takes its types from today's callers: run it on its own and review each type.
4. Fixes that delete code (`Unused*`, `PossiblyUnused*`) and `ClassMustBeFinal` follow the unused-code rule
   in SKILL.md, not Psalter.

`MissingOverrideAttribute` (`ensureOverrideAttribute`, on by default): `--issues=MissingOverrideAttribute` adds
`#[\Override]`. The class `Override` exists from PHP 8.3: for 8.0 to 8.2 propose `symfony/polyfill-php83` first; for 7.x,
where `#[…]` is a comment, propose `ensureOverrideAttribute="false"`.

`MissingClassConstType` is reported only for PHP 8.3 and later, and Psalter doesn't fix it.

`InvalidAttribute` on `#[\ReturnTypeWillChange]`: `--explain=InvalidAttribute`.

## Phase 3 — The rest by hand, sources before users

Fix in this order and rerun the preview between the steps: each step removes issues of the next.

1. Declarations: `Missing*Type`, `Invalid*ReturnType`, `MismatchingDocblock*`, template issues
   (`MissingTemplateParam`, `TooManyTemplateParams`).
2. `Possibly*`: `null` and `false` handling, see SKILL.md.
3. `Mixed*` (level 1): narrow outside data, add templates and shapes; many go once step 1 is done.
4. The other types of level 1, each as its `--explain` page says: `RedundantNullsafeOperator`,
   `DynamicPropertyAssignment`, `MissingStrictParameter` and `LooseEqualityComparison`. The last two are a choice the code
   must state. Matching types don't make `==` and `===` equivalent (`'1e1' == '10'` is `true`), so where the code relies on
   `==`, pass `false` as `$strict` or convert the operand; keeping a `==` with a `@psalm-suppress` needs the user's yes.

One type at a time: `php scripts/summary.php <report> --type=<Type> --snippets`.

## Phase 4 — Switch and gate

1. Set `errorLevel="<N-1>"` in `psalm.xml`, without asking.
2. Agreed leftovers: `--set-baseline=<file>` rewrites the whole baseline, old entries included.
3. **Gate:** `vendor/bin/psalm --no-progress --no-cache` exits `0`.
4. Unless the level is now `1`, start again at Phase 1 with the next level.

## Tightening passing types

Psalm is green and the request is for narrower types; Psalm reports nothing to go by, so start from the
public API, interfaces first. `@psalm-check-type-exact` ([debugging.md](debugging.md)) shows what Psalm
infers today before you write the new type; type syntax and `@psalm-immutable`:
[annotations.md](annotations.md).

A narrowed `@param` on an interface is inherited by every implementation without its own docblock, so a
guard there becomes `RedundantCondition`:

```php
interface Named
{
    /** @param non-empty-string $name */
    public function set(string $name): void;
}

final class Impl implements Named
{
    #[\Override]
    public function set(string $name): void { assert($name !== ''); }  // RedundantCondition
}

final class Impl2 implements Named
{
    /** @param string $name */
    #[\Override]
    public function set(string $name): void { assert($name !== ''); }  // no issue: keeps its own guard
}
```

**Gate:** the whole project exits `0` and the tests pass.
