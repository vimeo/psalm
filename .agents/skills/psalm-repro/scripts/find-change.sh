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

[ $# -eq 3 ] || [ $# -eq 4 ] || { echo "$usage" >&2; exit 2; }
old=$1
new=${4:-origin/master}
project=$(cd -- "$2" && pwd) || exit 2
pattern=$3
[ -f psalm ] || { echo "run it in the root of a Psalm worktree" >&2; exit 2; }
[ -z "$(git status --porcelain --untracked-files=no)" ] || { echo "the worktree has changes" >&2; exit 2; }
start=$(git symbolic-ref -q --short HEAD || git rev-parse HEAD)
trap 'git bisect reset -q >/dev/null 2>&1; git checkout -q "$start"' EXIT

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
[ "$at_old" -ne "$at_new" ] || { echo "the same at $old and $new: matches=$((1 - at_old))"; exit 1; }

git checkout -q "$start"
git bisect start --first-parent "$new" "$old" >/dev/null || exit 2
export -f matches
# "bad" means: behaves like the new commit
git bisect run bash -c 'matches "$1" "$2"; rc=$?; [ "$rc" -ne 125 ] || exit 125; [ "$rc" -ne "$3" ]' \
    _ "$project" "$pattern" "$at_new" >/dev/null || exit 2
git log -1 --format='%h %s' refs/bisect/bad
