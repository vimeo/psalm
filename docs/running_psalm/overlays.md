# Overlay analysis

Overlay analysis is experimental: the options, the exit statuses and the JSON output may change in any release.

Overlay analysis answers one question: which issues would this project have if some files had other contents, that it does not have now? Mutation testing (a mutant either breaks the types or not), editors and coding agents ask it. The project files and what Psalm reads from the cache are never changed.

```php
<?php // src/A.php
namespace App;

class A
{
    public function foo(): int
    {
        return 1;
    }
}
```

```php
<?php // src/B.php
namespace App;

final class B
{
    public function useA(A $a): int
    {
        return $a->foo();
    }
}
```

```bash
vendor/bin/psalm --record-references        # once, and after every change on disk
sed 's/public function foo/private function foo/' src/A.php > /tmp/A.php
vendor/bin/psalm --overlay=src/A.php=/tmp/A.php --output-format=json
# exit 2
# {"protocol":0,"new_issues":[{"severity":"error","type":"InaccessibleMethod","file_name":"src/B.php","line_from":8,...}],
#  "analyzed_files":["src/A.php","src/B.php"],"not_checked":["unused_code","taint"],"not_modelled":[],
#  "strategy":"S1"}
```

## What counts as new

An issue is new when the analysis with the overlays has it more often than the analysis without them, comparing the file, the type and the message. The positions and the literal values a message quotes are left out (and types, in the message of a plugin that quotes them after words Psalm's own messages do not use). With `return "1";` already reported in `A::foo()`:

```php
return  "1";       // not new: the same issue on a moved or rewritten line
return "2";        // not new: the same issue with another string
return [];         // InvalidReturnStatement: array<never, never> is another type
```

So an edit that only changes a literal in code that already has the issue is not reported, as long as the issue keeps its type and the types it prints apart from the literal. Another enum case is not a literal: `return Suit::Clubs;` instead of `return Suit::Hearts;` counts as another issue.

Psalm reports an unknown class in a return type of a dependency only once, at the first call in the project. If the edit adds another call, or removes that one, the issue is not new.

With `return "1";` in the baseline, `return "2";` is not new either, although a normal run reports it: its `<code>` is not in the baseline.

The baseline and `issueHandlers` apply as in a normal run, under the original path. The baseline covers the issues that were there before the overlay first: a new issue becomes `info` only through an entry nothing else uses. `UnusedPsalmSuppress`, `UnusedBaselineEntry` and `UnusedIssueHandlerSuppression` are never new.

Every new issue is listed with its `severity`. The exit status looks at `error` only:

| Exit status | Meaning |
| --- | --- |
| `0` | no new issue with the severity `error` |
| `2` | at least one |
| `255` | no answer: a config error, a missing or out of date reference index, an invalid overlay, a timeout, a crash |

Overlays go only with options that configure the analysis and its output. Psalm refuses the others (`invalid_request`) rather than ignore them:

```bash
vendor/bin/psalm --overlay=src/A.php=/tmp/A.php --threads=4 --output-format=json  # answers
vendor/bin/psalm --overlay=src/A.php=/tmp/A.php --no-file-cache                    # answers: needed when --record-references ran with it
vendor/bin/psalm --overlay=src/A.php=/tmp/A.php --report=psalm.sarif               # exit 255: writes a file
vendor/bin/psalm --overlay=src/A.php=/tmp/A.php --no-reference-cache               # exit 255: the reference index is in that cache
```

With `--output-format=json` a failure prints `{"protocol":0,"error":{"kind":"...","message":"..."}}`. The kinds are `invalid_request`, `invalid_overlay`, `unsupported`, `references_not_recorded`, `references_stale`, `project_changed`, `worker_failed`, `timeout`, `cancelled`, `config` and `memory_limit`.

## Which files are analysed

Psalm analyses the overlaid files and the files their changes can reach, and lists them in `analyzed_files`. `strategy` says how far the changes reach:

| `strategy` | What the overlays change | Files analysed |
| --- | --- | --- |
| `S0` | nothing other files can see, such as a method body | the overlaid files, the classes inheriting from them, the users of their traits and the files including them |
| `S1` | the visibility of a method: `public function foo()` to `private function foo()` | those of `S0` and the files calling that method |
| `S2` | another part of a declaration: a type, a parameter, a default value | those of `S0` and the files that depend on the overlaid files according to the reference index |
| `S3` | the declarations there are: a class added, a function or a member added or removed; a global constant; or what a class is: its parent, its interfaces, its traits, its templates, the signature of `__invoke()`, the type or the visibility of a property | every project file |
| `S3-fresh` | a class removed or renamed (`S3` in a file that Composer always loads), a class constant, an enum case, or a function of an autoload file (any function with `allFunctionsGlobal`); or a file in which Psalm finds an error before the analysis, such as a method declared twice | every project file, in a separate process that scans the overlays: slower |
| `whole` | anything, in a request with `"whole_project": true` (one that needs a separate process says `S3-fresh`) | every project file, with the passes over the whole project |

Without `whole_project`, passes over the whole project do not run, see [What an answer leaves out](#what-an-answer-leaves-out).

`--record-references` makes the normal run write a reference index into the cache, so the run needs a cache it writes to (no `--no-cache`, `--no-reference-cache` or `noCache="true"`). Overlay analysis needs the index, and refuses it when a project file, an extra file, a stub file, another file the run read outside `vendor`, `composer.json`, the `autoloader` file, a plugin file or the baseline differs from what the recording run found before it read them. A changed config (with the files it includes through XInclude) or `composer.lock` leaves no cache for the index. Overlay analysis writes nothing to the cache but compiled code of Psalm itself, which PHP adds to the `opcache` directory of the recording run. So it also refuses a cache that has nothing for its config and its version of Psalm (`references_not_recorded`), rather than parse the whole project into memory. Record with the baseline options the overlay runs use (`--use-baseline`, `--ignore-baseline`):

```bash
vendor/bin/psalm --overlay=src/A.php=/tmp/A.php
# exit 255: The cache has no reference index: run `psalm --record-references` first
```

## What an answer leaves out

Two lists of the JSON output name what the answer does not cover. Neither changes the exit status: `0` with a list that is not empty does not mean that a normal run finds nothing new.

`not_checked` names the passes over the whole project that the config runs and this answer skipped. `"whole_project": true` in a request runs them, and analyses every project file:

```bash
echo '{"overlays": [{"path": "src/A.php", "replacement": "/tmp/A.php"}]}' \
  | vendor/bin/psalm --overlays-from=- --output-format=json
# "not_checked":["unused_code","taint"]    a new unused method or tainted output is not reported
echo '{"whole_project": true, "overlays": [{"path": "src/A.php", "replacement": "/tmp/A.php"}]}' \
  | vendor/bin/psalm --overlays-from=- --output-format=json
# "not_checked":[]                         both are reported
```

`unused_code` includes `ClassMustBeFinal`. The third pass is `purity_suggestions`, for a config with `suggestPurityAnnotations="true"`.

`not_modelled` names every enabled plugin, for `whole_project` requests too. Psalm does not know which files a plugin reads, so an overlay of a migration, a route file or a template can miss or misjudge what the plugin reports:

```bash
# the overlay changes $table->string('title') to $table->integer('title') in a migration,
# and src/Titles.php returns $post->title from a method declared string
vendor/bin/psalm \
  --overlay=database/migrations/2026_01_01_000000_create_posts_table.php=/tmp/create_posts_table.php --output-format=json
# exit 0, "not_modelled":["psalm/laravel"]    a normal run reports InvalidReturnStatement in src/Titles.php
```

The custom scanners and checkers of [`<fileExtensions>`](configuration.md#fileextensions) are not listed.

## Known limits

In these cases the exit status can be `0` although a normal run reports a new issue. The comment names the change in the overlay and what is missed:

```php
// in a file Composer always loads ("files" in the autoload section)
if (!class_exists('App\Old')) {
    class_alias(\App\A::class, 'App\Old');  // removed: new \App\Old() stays valid
}

// in one such file, with const BASE = 1; in another
const DOUBLE = BASE * 2;                   // BASE = 2: DOUBLE can stay 2

// with public const X = 1; in class A
enum E: int { case One = A::X; }           // A::X = 2: E::One->value === 1 stays valid

// a method in another file than class A
/** @return ($x is 1 ? int : string) */
public function f(int $x = A::X)           // A::X = 2: f() still returns int
```

The last two keep the value that `A::X` had when Psalm scanned them. In a method body, `A::X` has its new value.

## Several files, inline contents

`--overlays-from=FILE` (or `-` for standard input) takes the same request as the server:

```bash
echo '{"overlays": [{"path": "src/A.php", "contents": "<?php ..."}, {"path": "src/B.php", "replacement": "/tmp/B.php"}]}' \
  | vendor/bin/psalm --overlays-from=- --output-format=json
```

Relative paths are relative to the directory Psalm runs in, on every transport: `--overlay`, `--overlays-from` and the server.

Overlays of files that do not exist yet, and `{"path": "...", "deleted": true}`, answer `unsupported` for now. So does an overlay that removes a class of an autoload file next to a change that needs a separate process: that process would load the class again. Overlays of the config, the baseline, `composer.json`, `composer.lock`, the `autoloader` file, plugin files and stub files (preloaded or not) are `invalid_overlay`.

## Timeouts

`--overlay-timeout=SECONDS` stops the analysis and exits with `255` (kind `timeout`). It counts from the start of the process: loading the config and scanning the project count too, and the processes the run starts stop with it. For Infection, set it below Infection's own timeout, and count `0` as escaped, `2` as killed and anything else as not killed.

`"timeout_ms"` in a request read with `--overlays-from` counts from the start of the process as well, and stops the analysis from the moment the request is read. With both, the earlier one counts. In the server, `timeout_ms` counts from when the server receives the request: the time the server takes to start and the time the request waits for a free thread count.

The time runs until the caller has read the answer. If Psalm waits where PHP handles no signal (for a lock, for example), it is killed a second after the timeout: the exit status is then `255`, or the signal if Psalm did not have to restart PHP with other settings.

Without pcntl (Windows), the deadline is PHP's time limit, which counts whole seconds: a run may take up to a second longer than its timeout, and a run that finishes past its timeout still exits with `timeout`. On Linux without pcntl, that limit counts CPU time only, so the time Psalm waits is not included, and a signal to the command stops only its first process.

## Protocol versions

`protocol` is `0` while overlay analysis is experimental: the envelope and the server's answers may change in any release. Clients compare the number exactly, and ignore keys they do not know. From `1` on, a change that removes or redefines a key raises it, and a new key does not.

## Server (experimental)

`psalm --overlay-server [--threads=N]` reads JSON-RPC 2.0 requests from standard input, one per line, and writes the answers to standard output. The protocol may still change. Linux and macOS only.

```text
→ {"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocol":0}}
← {"jsonrpc":"2.0","id":1,"result":{"protocol":0,"psalm_version":"...","root":"...","identity":"9d3c…","capabilities":{"whole_project":true,"new_files":false,"deleted_files":false,"cancel":true}}}
→ {"jsonrpc":"2.0","id":2,"method":"analyze","params":{"overlays":[{"path":"src/A.php","contents":"<?php ..."}]}}
← {"jsonrpc":"2.0","id":2,"result":{"protocol":0,"new_issues":[...],"analyzed_files":[...],"not_checked":[...],"not_modelled":[...],"strategy":"S1"}}
→ {"jsonrpc":"2.0","id":3,"method":"projectChanged","params":{}}
← {"jsonrpc":"2.0","id":3,"result":{}}
→ {"jsonrpc":"2.0","method":"$/cancel","params":{"id":2}}
→ {"jsonrpc":"2.0","id":4,"method":"shutdown"}
```

Keep standard input open until the answers arrive: its end stops the server. What code of the project or a plugin prints goes to standard error, never into an answer.

Up to `--threads` requests run at once, as far as the memory allows, and answers may come out of order. The id of a request must not be the id of another one that has no answer yet: such a request is answered with `invalid_request`.

The same `identity` means the same answers: it changes with the config, the version of Psalm and the recorded files.

A request takes two passes over its files, with and without the overlays, each in a process of its own. `--memory-limit` is for the server and all its passes together; without it the limit is the memory of the machine or its container. Psalm counts 256 MB for the answers it keeps, the scanned project once, and twice its size for each pass:

```bash
# a project that takes 600 MB once scanned
vendor/bin/psalm --overlay-server --threads=8 --memory-limit=8G    # 6 passes at once, the others wait
vendor/bin/psalm --overlay-server --threads=8 --memory-limit=3G    # 1 pass at once: slower, the same answers
vendor/bin/psalm --overlay-server --threads=8 --memory-limit=2G    # every request gets memory_limit
# The server needs 2056 MB for this project, and --memory-limit or the machine allows 2048 MB
```

The time a request waits for memory counts towards its `timeout_ms`, and `$/cancel` works meanwhile.

When the snapshot process cannot start, every request is answered with the kind of the failure, such as `config`, `references_stale` or `memory_limit`, and so is the `projectChanged` that started it. The server tries again with a request that comes a few seconds later, or at once after `projectChanged`. Without pcntl (Windows) the server answers every request with `unsupported`: run `psalm --overlays-from=-` for each request there.

The server answers about the project it scanned. After a change on disk to a project file, the config or another recorded file, every request gets `project_changed` until you record again and say so:

```bash
vendor/bin/psalm --record-references     # finishes while the server runs
```

```text
→ {"jsonrpc":"2.0","id":5,"method":"analyze","params":{...}}
← {"jsonrpc":"2.0","id":5,"error":{"code":-32000,"message":"The project is not the one Psalm scanned (/app/src/B.php changed): ...","data":{"kind":"project_changed"}}}
→ {"jsonrpc":"2.0","id":6,"method":"projectChanged","params":{}}
← {"jsonrpc":"2.0","id":6,"result":{}}
→ {"jsonrpc":"2.0","id":7,"method":"analyze","params":{...}}      # answered
```

Three changes go unnoticed, so record again and send `projectChanged` after them: a new `psalm.xml` next to the `psalm.xml.dist` the server uses, a new or edited stub file that only a plugin registers, and a new file in the directory of a plugin.

`psalm --clear-cache` and `psalm --consolidate-cache` do not wait for the server either. On Windows they wait for the overlay commands that are running, a few seconds each.
