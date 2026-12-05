#!/usr/bin/env bash
# One full self-analysis of a worktree under the shared lock, which tells a crash apart from a clean run.
# usage: self-analysis.sh [<worktree>]    PSALM_THREADS=<n> to limit memory, TIMEOUT=<seconds> (default 300)
# exit 0: no errors; 2: errors; 3: Psalm did not finish.
set -uo pipefail

cd -- "${1:-.}" || exit 3
summary='errors? found|No errors found|^[0-9]+ issues?(,|$| )'
lock=/tmp/psalm-self-analysis.lock
if [ "$(uname)" = Darwin ]; then
    locked=(lockf -k "$lock")
else
    locked=(flock "$lock")
fi
args=(--no-cache --output-format=console --no-progress)
[ -z "${PSALM_THREADS:-}" ] || args+=("--threads=$PSALM_THREADS")
out=$(mktemp) || exit 3
"${locked[@]}" timeout "${TIMEOUT:-300}" php ./psalm "${args[@]}" >"$out" 2>&1
rc=$?
if { [ "$rc" -ne 0 ] && [ "$rc" -ne 2 ]; } || ! grep -qE "$summary" "$out"; then
    echo "DID NOT FINISH rc=$rc, full output in $out" >&2
    head -5 "$out" >&2
    exit 3
fi
grep -E "^ERROR|$summary" "$out"
echo "full output in $out"
exit "$rc"
