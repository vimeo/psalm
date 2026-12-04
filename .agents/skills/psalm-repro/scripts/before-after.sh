#!/usr/bin/env bash
# Runs single test cases on the branch and again with src/, stubs/ and dictionaries/ put back to the base.
# usage (in the branch's worktree): before-after.sh <test-file> <filter> [<test-file> <filter>]...
#        BASE=<ref> to compare with something else than origin/master
set -uo pipefail

[ $# -ge 2 ] && [ $(($# % 2)) -eq 0 ] || { echo "usage: before-after.sh <test-file> <filter> ..." >&2; exit 2; }
cd -- "$(git rev-parse --show-toplevel)" || exit 2
base=$(git merge-base HEAD "${BASE:-origin/master}") || exit 2
paths=(src stubs dictionaries)
untracked=$(git ls-files --others --exclude-standard -- "${paths[@]}")
[ -z "$untracked" ] || { echo "untracked files would stay in the base run, git add -N them: $untracked" >&2; exit 2; }
patch=$(mktemp) || exit 2
git diff --binary --no-ext-diff --src-prefix=a/ --dst-prefix=b/ "$base" -- "${paths[@]}" >"$patch" || exit 2
[ -s "$patch" ] || { echo "nothing differs from $base in ${paths[*]}" >&2; rm -f "$patch"; exit 2; }

run() {
    vendor/bin/phpunit --colors=never "$1" --filter "$2" 2>&1 | grep -E '^OK|^Tests:|No tests executed' | head -1
}

report() {
    local label=$1
    shift
    while [ $# -gt 0 ]; do
        echo "$label $2: $(run "$1" "$2")"
        shift 2
    done
}

report branch "$@"
restore() {
    trap - EXIT INT TERM
    if git apply "$patch"; then
        rm -f "$patch"
    else
        echo "NOT RESTORED: apply $patch by hand" >&2
        exit 1
    fi
}
git apply -R "$patch" || { echo "could not revert; the worktree is unchanged" >&2; exit 2; }
trap restore EXIT
trap 'exit 130' INT TERM
report base "$@"
