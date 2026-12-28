# Using Psalm with AI agents

Psalm ships an [MCP](https://modelcontextprotocol.io) server, `psalm-mcp`, and an
[agent skill](https://agentskills.io) that teaches agents to run Psalm and fix what it reports. The plugins below set
both up, together with the [language server](language_server.md). They run the Psalm of the project, which loads the
project's autoloader and plugins as `vendor/bin/psalm` does, so install it first:

```bash
composer require --dev vimeo/psalm
vendor/bin/psalm --init
```

## The skill of the installed Psalm

[`llm/skills`](https://github.com/roxblnfk/skills) copies the skill of the installed Psalm to the agents of the project,
and updates the copy when Composer updates Psalm:

```bash
composer require --dev llm/skills
composer skills:init --quick --target=.agents/skills --alias=.claude/skills
```

Or link the skill, in the root of the project:

```bash
mkdir -p .agents/skills .claude/skills
ln -s ../../vendor/vimeo/psalm/skills/psalm .agents/skills/psalm
ln -s ../../vendor/vimeo/psalm/skills/psalm .claude/skills/psalm      # Claude Code
```

Claude Code loads `.claude/skills/psalm` as a plugin if you start it in the root of the project: it asks you to approve
the MCP server, `vendor/bin/psalm-mcp`, and also starts the language server. If Composer installs to another directory,
[install the plugin](#claude-code) instead. Other agents get the skill alone, so [add the MCP server](#other-agents) to
them.

## Claude Code

```text
/plugin marketplace add psalm/agent-plugins
/plugin install psalm@psalm
```

The plugin adds the MCP tools, the skill of the installed Psalm, and the language server, which shows Claude Psalm's
errors after each edit. Claude Code then ignores the plugin in `.claude/skills`. The plugin also finds a Psalm in
`vendor-bin`, `tools` or a subdirectory of the repository, the PHAR, and a global Psalm.

To offer the plugin to everyone who opens the project, add this to `.claude/settings.json`:

```json
{
  "extraKnownMarketplaces": {
    "psalm": {
      "source": {"source": "github", "repo": "psalm/agent-plugins"}
    }
  },
  "enabledPlugins": {"psalm@psalm": true}
}
```

The plugins of [psalm/agent-plugins](https://github.com/psalm/agent-plugins) run Psalm with `php`, in the project of
the directory the agent starts in. Two environment variables change that:

```bash
PSALM_PHP=/usr/bin/php8.4              # the PHP binary that runs Psalm
PSALM_PROJECT_DIR=/repo/backend        # the project, if several directories have a psalm.xml
```

## OpenCode

```bash
opencode plugin add github:psalm/agent-plugins
```

The plugin adds the MCP tools and the skill. In OpenCode 1, it also starts the language server if `opencode.json` has an
`"lsp"` section, and doesn't add the skill, so [install it](#the-skill-of-the-installed-psalm).

## Gemini CLI

```bash
gemini extensions install https://github.com/psalm/agent-plugins
```

The extension adds the MCP tools and the skill.

## Other agents

Any MCP client can start `psalm-mcp` in the project directory, or pass the directory with `--root`:

```bash
claude mcp add psalm -- php vendor/bin/psalm-mcp          # Claude Code, without the plugin
codex mcp add psalm -- php vendor/bin/psalm-mcp           # Codex
```

```json
{
  "mcpServers": {
    "psalm": {
      "command": "php",
      "args": ["vendor/bin/psalm-mcp"]
    }
  }
}
```

If PHP runs in a container, start the server there:

```bash
claude mcp add psalm -- docker compose exec -T php vendor/bin/psalm-mcp
```

The file is `.cursor/mcp.json` for Cursor. With the PHAR, the command is
`php psalm.phar --mcp`. `psalm-mcp --help` lists the options: `--config`, `--use-baseline`, `--php-version`, ….

## Project instructions

An agent uses the MCP tools and the skill only when it decides to. These lines in `AGENTS.md` (`CLAUDE.md` for
Claude Code) make running Psalm the default:

```markdown
## Psalm
- Check the PHP files you change with `psalm_check` (or `vendor/bin/psalm --show-info=true <files>`), and the whole
  project before you finish.
- Before fixing an unfamiliar issue, run `vendor/bin/psalm --explain=<IssueType>`.
- Don't add `@psalm-suppress` or baseline entries, or raise `errorLevel`, without asking.
```

## Checking the whole project when Claude Code stops

The language server reports the issues of the edited files. Unused code and taint paths between files show up only in
a run on the whole project. A [`Stop` hook](https://code.claude.com/docs/en/hooks#stop) runs it when Claude wants to
finish. A full run can be slow on a large project, so the plugin doesn't add this hook.

`.claude/settings.json`:

```json
{
  "hooks": {
    "Stop": [
      {"hooks": [{"type": "command", "command": "${CLAUDE_PROJECT_DIR}/.claude/hooks/psalm-stop.sh", "args": []}]}
    ]
  }
}
```

`.claude/hooks/psalm-stop.sh` (executable, needs `jq`):

```bash
#!/bin/bash
[ "$(jq -r '.stop_hook_active // false')" = true ] && exit 0
cd "$CLAUDE_PROJECT_DIR" || exit 1
output=$(vendor/bin/psalm --no-progress --output-format=compact 2>&1)
status=$?
[ "$status" = 0 ] && exit 0
printf '%s\n' "$output" >&2
[ "$status" = 2 ] && exit 2 || exit 1
```

* Psalm finds issues: the hook exits `2`, and Claude keeps working with the issues.
* Claude tries to stop again (`stop_hook_active`): the hook exits `0`, so an issue that needs you doesn't loop.
* Psalm fails, for example without `psalm.xml`: the hook exits `1`, which Claude Code shows as a hook error and
  doesn't block on.

## Tools

`psalm-mcp` keeps the codebase in memory, like the language server, and reloads the files that changed on disk before
each call. When `psalm.xml`, the baseline, a dependency or a
[file declared by a plugin](plugins/authoring_plugins.md#declaring-the-files-your-plugin-reads) changed, it loads the
whole project again. If a [language server](language_server.md) of the project runs, such as the one of the Claude Code
plugin, `psalm-mcp` uses its memory for the tools that only read, except `psalm_references`, `psalm_trace` and checks
of the whole project (and except on Windows, or with options such as `--config`). The language server answers the
editor meanwhile. The answers are about the files on disk, not about unsaved text. Given `src/Greeter.php`:

```php
<?php
namespace Acme\SampleProject;

final class Greeter
{
    public function name(?User $user): string
    {
        return $user->getName();
    }
}
```

`psalm_check` with `paths: ["src/Greeter.php"]` returns the issues of the file in a fraction of a second:

```text
ERROR: PossiblyNullReference - src/Greeter.php:8:23 - Cannot call method getName on possibly null value (CWE-476) (see https://psalm.dev/083)
        return $user->getName();
```

If the result is too long for an agent, `psalm_check` returns the counts and the most important issues, security issues
first. `types: ["InvalidReturnType"]` returns only the issues of these types:

```text
4800 issues
By type: MissingReturnType 1200, MissingParamType 1200, …
By file: src/C0.php 80, src/C1.php 80, …

ERROR: MissingReturnType - src/C0.php:4:19 - Method B\C0::m0 does not have a return type
…

Showing 230 of 4800: 4570 issues NOT shown. Call psalm_check with `types` or narrower `paths` to see others.
All the issues, with their taint traces: /tmp/psalm-mcp-4f1c9a2e7b3d5806/check-1.json
```

`psalm_check` also reports the issues that the `errorLevel` of `psalm.xml` downgrades to info, as `INFO` (`show_info:
false` leaves them out). `psalm --init` picks the level at which a project has few errors, so a messy project starts at
a lenient one; while the level isn't 1, `psalm_check` tells the agent that its INFO issues are bugs to fix like errors
in the files it changes, and to offer to bring the project to level 1 when its task is done. It lowers `errorLevel` on
its own, one level each time the project passes, only when the request is about Psalm, a cleanup or strictness, or the
user agrees. Raising the level, a suppression and a baseline remain the user's call.

Without `paths`, it analyses every file of the project again in the codebase it keeps in memory, like a `psalm` run on
the whole project, which also reports unused code, unused suppressions, taint issues and a type coverage below
[`minTypeCoverage`](configuration.md#mintypecoverage). With `types`, it shows those issues of the last run, unless a
project file changed since. Calls that need the codebase wait for that analysis; if
the agent cancels the call, the server drops the codebase and loads the project again at the next call (except on
Windows, where it handles one call at a time).

`psalm_inspect` with `file: "src/Greeter.php", line: 8, text: "getName"` shows the type Psalm infers there, and what
the name refers to:

```text
`getName()` at 8:23
  type: string

`getName` at 8:23
  symbol: Acme\SampleProject\User::getName, declared at src/User.php:14:21
    public function getName(): string
```

`psalm_references` with `symbol: "Acme\SampleProject\User::getName"` lists the uses of a class, function, method,
property or constant:

```text
1 reference to Acme\SampleProject\User::getName:
src/Greeter.php:8:23 return $user->getName();
```

`psalm_symbols` with `query: "name"` finds classes, functions and members by a part of their name:

```text
Acme\SampleProject\Greeter::name (method, src/Greeter.php:6)
Acme\SampleProject\User::$name (property, src/User.php:11)
Acme\SampleProject\Named (interface, src/User.php:4)
…
```

`psalm_members` with `file: "src/Greeter.php", line: 8, text: "$user"`, or `type: "Acme\SampleProject\User"`, lists what
the type offers, also the inherited and the magic members, with type arguments filled in:

```text
Acme\SampleProject\User (final class, src/User.php:9) implements Acme\SampleProject\Named

Properties:
private string $name  // line 11

Methods:
final public function getName(): string  // line 14
```

`psalm_implementations` with `symbol: "Acme\SampleProject\Named::getName"` lists the methods that override or implement
a method, or what extends, implements or uses a class:

```text
1 method overrides or implements Acme\SampleProject\Named::getName (interface, src/User.php:6):
Acme\SampleProject\User::getName (class, src/User.php:14)
```

`psalm_trace` with `file: "src/index.php", types: ["TaintedHtml"]` runs the taint analysis of the whole project in that
codebase, unless no project file changed since the last trace, and returns each issue with its steps, also those in the
baseline:

```text
TaintedHtml - src/index.php:3:1 - Detected tainted HTML
  1. $_GET at src/index.php:2:9
     $name = $_GET["name"];
  2. $_GET['name'] at src/index.php:2:9
     $name = $_GET["name"];
  …
  6. call to echo at src/index.php:3:6
     echo "Hello $name";
```

`psalm_fix`, `psalm_rename` and `psalm_move` return the diff of a change and write nothing. `psalm_apply` writes it, unless
the files changed since, so it is the only tool that needs the permission to change files:

```text
psalm_fix     types: ["MissingReturnType"], paths: ["src"]                      # what `psalm --alter` fixes
psalm_rename  symbol: "Acme\SampleProject\User::getName", to: "getFullName"     # also Named::getName, and the calls
psalm_rename  symbol: "Acme\SampleProject\User", to: "Acme\Model\Customer"     # also moves the file
psalm_move    symbols: ["Acme\SampleProject\User::create"], into: "Acme\SampleProject\UserFactory"
psalm_apply   change: "1"                                                       # the number that the preview returned
```

`psalm_explain` with `issue: "PossiblyNullReference"` (or `83`) returns the documentation of the issue type, like
[`psalm --explain`](#explaining-an-issue).

## Running `psalm` from an agent

Psalm detects an AI coding agent and prints output for it: no progress, no colours, one line per issue and a short footer. There is nothing to configure.

```
$ vendor/bin/psalm
ERROR src/Greeter.php:5:21 MissingReturnType [*]: Method Greeter::greet does not have a return type, expecting non-falsy-string
ERROR src/Greeter.php:7:39 PossiblyNullArgument: Argument 1 of strtoupper cannot be null, possibly null value provided
ERROR src/Greeter.php:12:16 UndefinedMethod: Method Greeter::sya does not exist
3 issues
[*] 1 fixable with --alter --issues=MissingReturnType (add --dry-run to preview)
Explain an issue: psalm --explain=<IssueType>
```

* `[*]` marks the issues [`--alter`](#applying-fixes) can fix.
* A clean run prints `0 issues`.
* In a WordPress project where Psalm doesn't know the WordPress functions, the footer is followed by [the commands that install the plugin](plugins/using_plugins.md#installing-plugins).
* Exit status `0` means no errors (INFO issues may be left: `--show-info=true` prints them), `2` means errors or a type coverage below the minimum, `1` means Psalm itself failed (bad config, crash) and says nothing about the code, `124` means the run stopped at its [`--timeout`](command_line_usage.md#time-limit) and checked only the files it analysed. A pipe such as `| tail` hides it.
* A run on single files is for iterating. Only a run on the whole project reports unused code (`UnusedClass`, `PossiblyUnusedMethod`, …) and taint paths that cross files.

### What changes under an agent

| | Agent | To get the usual behaviour |
|---|---|---|
| Progress | none | `--long-progress` |
| Colours | none | `FORCE_COLOR=1` |
| Output format | `compact` | `--output-format=console` |
| Footer | result, fixable and explain lines instead of time, memory and type coverage | unset the agent's variable: `env -u CLAUDECODE vendor/bin/psalm` |

Other output formats (`json`, `sarif`, `count`, …), reports written with `--report`, and `--explain`, `--help` and `--version` print the same with or without an agent.

### How Psalm detects an agent

Psalm looks for the variable each agent sets, such as `CLAUDECODE`, `CURSOR_AGENT`, `CODEX_THREAD_ID`, `GEMINI_CLI` or `COPILOT_CLI` (the full list is in [`CliUtils::runningUnderAiAgent()`](https://github.com/vimeo/psalm/blob/master/src/Psalm/Internal/CliUtils.php)). An agent marker wins over `CI`, because some agents set `CI=1` for the commands they run ([Cursor](https://prod.cursor.com/docs/agent/tools/terminal)).

For an agent Psalm doesn't know, set `AI_AGENT`:

```bash
AI_AGENT=my-agent vendor/bin/psalm
```

### Explaining an issue

```bash
vendor/bin/psalm --explain=PossiblyNullArgument
```

prints the documentation of the issue type for the installed Psalm version, offline: what it means, an example and how to fix it. It also takes a shortcode or a psalm.dev link ([`--explain`](command_line_usage.md#explaining-an-issue)).

### Applying fixes

```bash
vendor/bin/psalm --alter --issues=MissingReturnType --dry-run
```

prints the diff of the fix and writes nothing. Without `--dry-run` it writes the files; run Psalm again afterwards. See [Fixing code](../manipulating_code/fixing.md).

### Reading these docs as an agent

Every page is available as Markdown: start from [`llms.txt`](https://psalm.dev/llms.txt), and append `.md` to a page path (`https://psalm.dev/docs/running_psalm/issues/PossiblyNullArgument.md`) or send `Accept: text/markdown`. Fetching one page costs fewer tokens than the whole documentation.
