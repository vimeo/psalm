# Is it a Psalm bug?

Most surprising results come from the setup. Rule these out first:

1. `--no-cache` gives the same result.
2. The class or function is known to Psalm: autoloader, `<extraFiles>`, `ext-*` in `composer.json`, the
   framework's plugin ([config.md](config.md)).
3. The inferred types are what you think: `@psalm-check-type` along the way ([debugging.md](debugging.md)).
4. `docs/running_psalm/common_issues.md` and the issue's page (`vendor/bin/psalm --explain=IssueType`)
   don't describe the behaviour as intended.

## Minimal repro

The repro leaves the machine: the sandbox uploads it to psalm.dev, a third-party service, and the bug
report makes it public. Write it as a stand-in for the project's code, never an excerpt of it:

- **Self-contained:** one file that defines everything it uses, with no framework and no Composer packages.
- **Minimal:** only the code the bug needs; cut each line whose removal keeps the result.
- **Anonymized:** the project's classes, methods, properties, variables and values renamed to neutral ones
  (`Foo`, `bar()`, `$a`, `'x'`); no paths, URLs, credentials or business terms. Names Psalm treats specially
  stay: PHP's own classes and functions, magic methods, attributes.

Check after every step that the result is still the one you are reducing.

Show the user the finished file, tell them it goes to psalm.dev, and run the sandbox only once they agree:

```bash
php scripts/sandbox.php repro.php --types    # issues and inferred types from psalm.dev
php scripts/sandbox.php repro.php --php=8.3  # PHP version of the sandbox
```

The sandbox runs the latest development version of Psalm. If it doesn't show the problem, it may already be
fixed: compare with `vendor/bin/psalm --version`.

Locally, the same file in a scratch directory:

```xml
<?xml version="1.0"?>
<psalm errorLevel="1" findUnusedCode="false">
    <projectFiles><directory name="src"/></projectFiles>
</psalm>
```

`vendor/bin/psalm --no-cache -c /tmp/repro/psalm.xml --root=/tmp/repro`, with the file in `/tmp/repro/src/`. Judge
the run by its exit code: empty output can be a clean run or a crash.

## Reporting

Search first: `gh search issues --repo vimeo/psalm "<IssueType> <keyword>"`.

Draft the issue for the user from `.github/ISSUE_TEMPLATE/bug_report.md` of vimeo/psalm: the repro, what
Psalm reports, what was expected, `vendor/bin/psalm --version` and `php --version`. The template asks for a
psalm.dev link: the user pastes the repro on https://psalm.dev and shares it there, since a shared snippet is
public and permanent. The user opens the issue.
