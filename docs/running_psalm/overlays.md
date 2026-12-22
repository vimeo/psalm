# Overlay analysis

Overlay analysis is experimental: the options and the JSON output may change in any release. The [exit statuses](#what-counts-as-new) `0`, `2` and `255` keep their meaning.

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
#  "analyzed_files":["src/A.php","src/B.php"],"not_checked":["unused_code","taint"],"not_modelled":[]}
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

With `--output-format=json` a failure prints `{"protocol":0,"error":{"kind":"...","message":"..."}}`. The kinds are `invalid_request`, `invalid_overlay`, `unsupported`, `references_not_recorded`, `references_stale`, `project_changed`, `worker_failed`, `timeout` and `config`. The [server](#server) also has `cancelled` and `memory_limit`.

## Which files are analysed

Psalm analyses the overlaid files, the files their changes can reach, and lists them in `analyzed_files`. A change inside a method body reaches the overlaid file, the classes inheriting from it, the users of its traits and the files including it. A changed visibility of a method also reaches its callers. Another change to existing declarations (a type, a parameter, a default value) also reaches the files that depend on the overlaid file according to the reference index. Added or removed declarations reach every project file, and so does a change to what a class is (its parent, its interfaces, its traits, its templates), to the signature of `__invoke()`, to the type or the visibility of a property, to a global constant, a class constant, an enum case, or a function of an autoload file (any function with `allFunctionsGlobal`). The last three are analysed in a separate process, and so is a removed or renamed class, unless an autoload file declares it. Passes over the whole project do not run, see [What an answer leaves out](#what-an-answer-leaves-out).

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
// in a file Composer always loads ("files" in the autoload section), whose own code does not change
define('LEVEL', level());                  // level() returns 2: LEVEL stays 1
const LIMIT = \App\Settings::LIMIT;        // Settings::LIMIT = 6: LIMIT stays 5

// with public const X = 1; in class A
enum E: int { case One = A::X; }           // A::X = 2: E::One->value === 1 stays valid

// a method in another file than class A
/** @return ($x is 1 ? int : string) */
public function f(int $x = A::X)           // A::X = 2: f() still returns int
```

The last two keep the value that `A::X` had when Psalm scanned them. In a method body, `A::X` has its new value.

`LEVEL` and `LIMIT` keep the value they have in the process of Psalm. Code that compares them with the new value can also be reported although a normal run accepts it:

```php
return LIMIT === \App\Settings::LIMIT;     // Settings::LIMIT = 6: TypeDoesNotContainType, 5 is not 6
```

## Several files, inline contents

`--overlays-from=FILE` (or `-` for standard input) takes a JSON request:

```bash
echo '{"overlays": [{"path": "src/A.php", "contents": "<?php ..."}, {"path": "src/B.php", "replacement": "/tmp/B.php"}]}' \
  | vendor/bin/psalm --overlays-from=- --output-format=json
```

Relative paths are relative to the directory Psalm runs in.

`ORIGINAL` in `--overlay=ORIGINAL=REPLACEMENT` ends at the first equals sign with an existing file before it, so both paths can contain equals signs.

Overlays of files that do not exist yet, and `{"path": "...", "deleted": true}`, answer `unsupported` for now. So does an overlay that removes a class of an autoload file next to a change that needs a separate process: that process would load the class again. Overlays of the config, the baseline, `composer.json`, `composer.lock`, the `autoloader` file, plugin files, stub files (preloaded or not) and files that Psalm does not scan are `invalid_overlay`.

Psalm itself runs with the files Composer always loads as they are on disk. An overlay that changes a constant or a `class_alias()` there is `unsupported`, any other change is answered:

```php
const RETRIES = 3;                         // RETRIES = 4: unsupported
class_alias(\App\A::class, 'App\Old');     // removed: unsupported
function twice(int $i): int { return $i; } // return $i * 2: answered
```

## Timeouts

`--overlay-timeout=SECONDS` stops the analysis and exits with `255` (kind `timeout`). It counts from the start of the process: loading the config and scanning the project count too, and the processes the run starts stop with it. For Infection, set it below Infection's own timeout, and count `0` as escaped, `2` as killed and anything else as not killed.

`"timeout_ms"` in a request read with `--overlays-from` counts from the start of the process as well, and stops the analysis from the moment the request is read. With both, the earlier one counts.

The time runs until the caller has read the answer. If Psalm waits where PHP handles no signal (for a lock, for example), it is killed a second after the timeout: the exit status is then `255`, or the signal if Psalm did not have to restart PHP with other settings.

Without pcntl (Windows), the deadline is PHP's time limit, which counts whole seconds: a run may take up to a second longer than its timeout, and a run that finishes past its timeout still exits with `timeout`. On Linux without pcntl, that limit counts CPU time only, so the time Psalm waits is not included, and a signal to the command stops only its first process.

## Protocol versions

`protocol` is `0` while overlay analysis is experimental: the envelope and the messages of the server may change in any release. Clients compare the number exactly, and ignore keys they do not know. From `1` on, a change that removes or redefines a key raises it, and a new key does not.

## Server

`psalm --overlay-server` scans the project once and answers requests from standard input, for a tool that asks often. It gives the answers of `psalm --overlay` and refuses what that refuses. It speaks JSON-RPC 2.0, one message per line. Linux and macOS only.

```text
→ {"jsonrpc":"2.0","id":1,"method":"initialize"}
← {"jsonrpc":"2.0","id":1,"result":{"protocol":0,"psalm_version":"...","identity":"9d3c..."}}
→ {"jsonrpc":"2.0","id":2,"method":"analyze","params":{"overlays":[{"path":"src/A.php","contents":"<?php ..."}]}}
← {"jsonrpc":"2.0","id":2,"result":{"protocol":0,"new_issues":[...],"analyzed_files":[...],"not_checked":[...],"not_modelled":[...]}}
→ {"jsonrpc":"2.0","id":3,"method":"analyze","params":{"overlays":[...],"timeout_ms":5000}}
→ {"jsonrpc":"2.0","method":"$/cancel","params":{"id":3}}
← {"jsonrpc":"2.0","id":3,"error":{"code":-32000,"message":"The request was cancelled","data":{"kind":"cancelled"}}}
→ {"jsonrpc":"2.0","id":4,"method":"shutdown"}
← {"jsonrpc":"2.0","id":4,"result":{}}
```

`analyze` takes what `--overlays-from` takes. Its `timeout_ms` counts from when the server receives the request. The end of standard input stops the server, so keep it open until the answers arrive. The `identity` is the same for the same config, version of Psalm and recorded files.

Up to `--threads` requests run at once, and their answers can come in another order. Fewer run if the memory is too small, which is `--memory-limit`, or else the memory of the machine or the container. Psalm counts 256 MB, the scanned project, and four times its size for each request:

```bash
# a project that takes 600 MB once scanned
vendor/bin/psalm --overlay-server --threads=8 --memory-limit=16G   # 6 requests at once, the others wait
vendor/bin/psalm --overlay-server --threads=8 --memory-limit=4G    # 1
vendor/bin/psalm --overlay-server --threads=8 --memory-limit=3G    # every request fails with memory_limit
```

After a change on disk every request fails with `project_changed`. Record the references again, which works while the server runs, and send `projectChanged`:

```text
→ {"jsonrpc":"2.0","id":5,"method":"analyze","params":{...}}
← {"jsonrpc":"2.0","id":5,"error":{"code":-32000,"message":"The project is not the one Psalm scanned (/app/src/B.php changed): ...","data":{"kind":"project_changed"}}}
→ {"jsonrpc":"2.0","id":6,"method":"projectChanged"}
← {"jsonrpc":"2.0","id":6,"result":{}}
→ {"jsonrpc":"2.0","id":7,"method":"analyze","params":{...}}      # answered
```

The server does not notice a new stub file or a new file of `<extraFiles>`, a changed file that the config includes or only a plugin reads, and a new `psalm.xml` beside the `psalm.xml.dist` it uses. Send `projectChanged` after those too.

If the server cannot scan the project, every request fails with the reason, such as `config` or `references_stale`, until `projectChanged`.
