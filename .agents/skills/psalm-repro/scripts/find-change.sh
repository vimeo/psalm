#!/usr/bin/env bash
# Finds the first-parent commit that changed whether Psalm's output matches a pattern.
# usage (in a clean scratch worktree with vendor/): find-change.sh <old-commit> <project-dir> <grep -E pattern> [<new-commit>]
# The worktree is left on the commit it started from.
set -uo pipefail

usage="usage: find-change.sh <old-commit> <project-dir> <pattern> [<new-commit>]"

# exit 0: the pattern is in the output; 1: it is not; 125: Psalm did not run
matches() {
    local out rc
    out=$(php ./psalm --no-cache --root="$1" -c "$1/psalm.xml" --output-format=compact --no-progress \
        --show-info=true 2>&1)
    rc=$?
    [ "$rc" -eq 0 ] || [ "$rc" -eq 2 ] || return 125
    grep -qE -- "$2" <<<"$out"
}

# one step of `git bisect run`, which goes through sh and so loses exported functions.
# "bad" means: behaves like the new commit
if [ "${1:-}" = --probe ]; then
    matches "$2" "$3"
    rc=$?
    [ "$rc" -ne 125 ] || exit 125
    [ "$rc" -ne "$4" ]
    exit
fi

[ $# -eq 3 ] || [ $# -eq 4 ] || { echo "$usage" >&2; exit 2; }
self=$(mktemp) && cp -- "$0" "$self" || exit 2
old=$(git rev-parse --verify -q "$1^{commit}") || { echo "no commit $1" >&2; exit 2; }
new=$(git rev-parse --verify -q "${4:-origin/master}^{commit}") || { echo "no commit ${4:-origin/master}" >&2; exit 2; }
project=$(cd -- "$2" && pwd) || exit 2
pattern=$3
[ -f psalm ] || { echo "run it in the root of a Psalm worktree" >&2; exit 2; }
[ -z "$(git status --porcelain --untracked-files=no)" ] || { echo "the worktree has changes" >&2; exit 2; }
start=$(git symbolic-ref -q --short HEAD || git rev-parse HEAD)
trap 'git bisect reset -q >/dev/null 2>&1; git checkout -q "$start"; rm -f "$self"' EXIT

probe() {
    git checkout -q --detach "$1" || exit 2
    matches "$project" "$pattern"
    local rc=$?
    [ "$rc" -ne 125 ] || { echo "Psalm did not run at $1 (older commits may need another vendor/)" >&2; exit 2; }
    return "$rc"
}

probe "$old"
at_old=$?
probe "$new"
at_new=$?
[ "$at_old" -ne "$at_new" ] || { echo "the same at $1 and ${4:-origin/master}: matches=$((1 - at_old))"; exit 1; }

git checkout -q "$start"
git bisect start --first-parent "$new" "$old" >/dev/null || exit 2
git bisect run bash "$self" --probe "$project" "$pattern" "$at_new" >/dev/null || exit 2
git log -1 --format='%h %s' refs/bisect/bad
