#!/usr/bin/env python3
"""Runs the psalm.dev snippets the bot quoted on an issue and prints then/now.

usage: python3 -I issue-snippets.py <issue> <psalm-checkout>

Each snippet runs with the default and with a strict config, with assertions on.
It reads the bot's comments only: later snippets of other people are yours to check.
"""
import json
import os
import re
import subprocess
import sys
import tempfile

SNIPPET = re.compile(r"<summary>(https://psalm\.dev/r/\w+)</summary>\s*```php\n(.*?)```\s*```\n(.*?)```", re.S)
CONFIGS = {
    "default": 'errorLevel="1" findUnusedCode="false"',
    "strict": 'errorLevel="1" findUnusedCode="true" ensureArrayStringOffsetsExist="true" '
    'ensureArrayIntOffsetsExist="true"',
}


def run(psalm, code, config):
    with tempfile.TemporaryDirectory() as project:
        os.mkdir(f"{project}/src")
        with open(f"{project}/src/a.php", "w") as handle:
            handle.write(code)
        with open(f"{project}/psalm.xml", "w") as handle:
            handle.write(
                f'<?xml version="1.0"?>\n<psalm {config} findUnusedBaselineEntry="false">'
                '<projectFiles><directory name="src"/></projectFiles></psalm>\n'
            )
        result = subprocess.run(
            ["php", "-d", "zend.assertions=1", "-d", "assert.exception=1", f"{psalm}/psalm", "--no-cache",
             f"--root={project}", "-c", f"{project}/psalm.xml", "--output-format=compact", "--no-progress",
             "--show-info=true"],
            capture_output=True, text=True, timeout=300, cwd=project,
        )
    if result.returncode not in (0, 2):
        return [f"CRASH rc={result.returncode} {(result.stderr or result.stdout)[-400:]}"]
    return [line for line in result.stdout.splitlines() if re.match(r"(ERROR|INFO|SECURITY)", line)]


def main():
    if len(sys.argv) != 3 or not sys.argv[1].isdigit():
        sys.exit(__doc__)
    issue, psalm = sys.argv[1], os.path.abspath(sys.argv[2])
    if not os.path.isfile(f"{psalm}/psalm"):
        sys.exit(f"no psalm in {psalm}")
    data = json.loads(subprocess.check_output(
        ["gh", "issue", "view", issue, "--repo", "vimeo/psalm", "--json", "title,comments"]
    ))
    print(f"#{issue} {data['title']}")
    count = 0
    for comment in data["comments"]:
        if comment["author"]["login"] != "psalm-github-bot":
            continue
        for url, code, then in SNIPPET.findall(comment["body"].replace("\r\n", "\n")):
            count += 1
            print(f"--- snippet {count} {url}")
            for line in then.strip().splitlines():
                if line.strip():
                    print(f"[then]    {line}")
            for name, config in CONFIGS.items():
                for line in run(psalm, code, config) or ["(no issues)"]:
                    print(f"[{name}] {line}")
    if not count:
        print("no snippets of the bot")


main()
