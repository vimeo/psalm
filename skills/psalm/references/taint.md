# SECURITY findings (taint analysis)

Psalm follows values from sources (`$_GET`, request objects, …) to sinks (SQL, `echo`, shell, files, headers, …) and
reports a `Tainted*` issue at the sink. Docs: `docs/security_analysis/index.md`.

`compact` shows only the sink. For the path from source to sink use `psalm_trace`, or `--output-format=console` on
the files of the path or the whole project; a JSON report has it in `taint_trace`.

## Fixing

Fix the flow at the sink. `vendor/bin/psalm --explain=TaintedShell` (or `psalm_explain`) has the fixes for the kind of
sink, and what doesn't help. The most common ones:

- `TaintedSql`: bound parameters (`$pdo->prepare('… WHERE name = ?')`, `execute([$name])`); an allowlist for table and
  column names.
- `TaintedHtml`, `TaintedTextWithQuotes`: `htmlspecialchars($value, ENT_QUOTES)` where the value is put into HTML.
- `TaintedShell`: `escapeshellarg()` per argument, or an array command for `proc_open()`, unless its program is
  one that runs its arguments in a shell (`bash -c`, `ssh`, PowerShell).
- `TaintedFile`: resolve against a fixed directory and check the result, or map input to an allowlist.
- `TaintedInclude`: map input to an allowlist of files. The check of the directory doesn't clear it.
- `TaintedSSRF`: a fixed server, or an allowlist for the host.
- `TaintedRedirect`: a path of the application, a fixed server, or an allowlist of whole targets. A check of the host
  doesn't clear it.

A value can only carry the taints its type can hold: `(int) $_GET['id']`, `in_array($sort, ['name', 'date'], true)` and
an anchored `preg_match('/^[a-z0-9_]+$/', $id)` need no annotation.

A check Psalm can't follow still needs declaring. A path kept inside a directory:

```php
$path = realpath($this->directory . '/' . $name);
if ($path === false || !str_starts_with($path, $this->directory . DIRECTORY_SEPARATOR)) {
    return null;
}
/**
 * @psalm-taint-escape file
 * @psalm-taint-escape ssrf
 * @psalm-taint-escape url_path
 * @psalm-taint-escape url_component
 */
$safe = $path;
return file_get_contents($safe);
```

Name each kind the check removes and only those: a path resolved inside the directory is no longer a
user-chosen path, and `realpath()` never returns a URL. The kinds are listed in
`docs/security_analysis/index.md`; `input` names all the kinds of user input at once (not `pii` or the secrets)
and fits only a function that really removes every one.

## Annotations

On your own code, `<kind>` as in the table of `docs/security_analysis/index.md`:

- `@psalm-taint-escape <kind>`: a sanitiser. One for HTML attributes escapes both `html` and `has_quotes`.
- `@psalm-taint-sink <kind> $param`, also one key: `shell $options['command']` (`docs/security_analysis/custom_taint_sinks.md`).
- `@psalm-taint-source <kind>`, on a function, a property or a parameter (`docs/security_analysis/custom_taint_sources.md`).
  Personal data has no built-in source: mark its sources `pii`, and the logs it must not reach as `log` sinks.
- `@psalm-taint-unescape <kind>`: a function that undoes an escape, such as a decoder.
- `@psalm-flow ($format, $args) -> return`: the parameters that reach the result of a function Psalm can't follow
  (an extension, `eval`, code it doesn't analyse): `docs/security_analysis/taint_flow.md`.

## False positives

- Output of command-line code: `@psalm-cli-only` on the function, method or class. For `CliOnlyCall` at a caller, mark it
  too, or guard the call with `PHP_SAPI === 'cli'`.
- One helper mixes the taints of all its callers: `@psalm-taint-specialize` tracks each call separately.
- Paths through test code: propose `<taintAnalysis><ignoreFiles>` in `psalm.xml`.

A finding you expected is missing: `--dump-taint-graph=taints.dot` shows the paths Psalm followed.
