#!/usr/bin/env python3
"""Resolves "both sides added provider entries" conflicts of a big test file.

usage: resolve-provider-conflict.py <worktree> <path-in-worktree>

Tries the ways to join each hunk and keeps one only if `php -l` passes and every
12-space-indented `'name' => [ ... ],` entry of both parents is in the result verbatim.
Only entries are checked: still compare the other changed lines (AGENTS.md "Tests").
"""
import itertools
import re
import subprocess
import sys

HUNK = re.compile(
    r"^<<<<<<< [^\n]*\n(.*?)(?:^\|{7}[^\n]*\n.*?)?^=======\n(.*?)^>>>>>>> [^\n]*\n", re.M | re.S
)
ENTRY = re.compile(r"^            '((?:[^'\\]|\\.)+)' => \[\n(.*?)\n            \],\n", re.M | re.S)
CLOSE = "            ],\n"


def git(worktree, *args):
    return subprocess.run(["git", "-C", worktree, *args], capture_output=True, text=True)


def other_parent(worktree):
    for ref in ("MERGE_HEAD", "REBASE_HEAD", "CHERRY_PICK_HEAD"):
        if git(worktree, "rev-parse", "-q", "--verify", ref).returncode == 0:
            return ref
    sys.exit("no merge, rebase or cherry-pick in progress")


def candidates(hunk, after):
    ours, theirs = hunk.group(1), hunk.group(2)
    found = re.match(r"(.*?^" + re.escape(CLOSE) + ")", after, re.M | re.S)
    tail = found.group(1) if found else ""
    for first, second in ((ours, theirs), (theirs, ours)):
        yield first + second
        yield first + CLOSE + second
        yield first + tail + second


def main():
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    worktree, path = sys.argv[1:]
    target = f"{worktree}/{path}"
    with open(target, newline="") as handle:
        original = handle.read()
    hunks = list(HUNK.finditer(original))
    if not hunks:
        sys.exit("no conflict markers")
    if len(hunks) > 6:
        sys.exit(f"{len(hunks)} hunks: too many to try, resolve by hand")

    parents = {}
    for rev in ("HEAD", other_parent(worktree)):
        shown = git(worktree, "show", f"{rev}:{path}")
        if shown.returncode:
            sys.exit(shown.stderr)
        parents[rev] = ENTRY.findall(shown.stdout)

    choices = [list(candidates(hunk, original[hunk.end():])) for hunk in hunks]
    for combo in itertools.product(*choices):
        parts, last = [], 0
        for hunk, text in zip(hunks, combo):
            parts += [original[last:hunk.start()], text]
            last = hunk.end()
        result = "".join(parts) + original[last:]
        with open(target, "w", newline="") as handle:
            handle.write(result)
        if subprocess.run(["php", "-l", target], capture_output=True).returncode:
            continue
        have = set(ENTRY.findall(result))
        if all(entry in have for entries in parents.values() for entry in entries):
            print("resolved; check the lines outside provider entries")
            return

    with open(target, "w", newline="") as handle:
        handle.write(original)
    sys.exit("no way of joining the hunks keeps every entry: resolve by hand (file unchanged)")


main()
