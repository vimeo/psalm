#!/usr/bin/env bash
# One line per PR: state, mergeability, failing and pending checks, unresolved review threads.
# usage: status.sh [--wait] <pr>...
# --wait first polls until no check of any PR is pending (run it in the background).
set -uo pipefail

repo=vimeo/psalm
wait=0
if [ "${1:-}" = --wait ]; then
    wait=1
    shift
fi
[ $# -gt 0 ] || { echo "usage: status.sh [--wait] <pr>..." >&2; exit 2; }

# prints "<bucket> <name>" per check; fails when the checks could not be read
checks() {
    local out
    out=$(gh pr checks "$1" --repo "$repo" --json name,bucket --jq '.[] | "\(.bucket) \(.name)"' 2>/dev/null)
    [ -n "$out" ] || return 1
    printf '%s\n' "$out"
}

if [ "$wait" = 1 ]; then
    while :; do
        left=0
        for n in "$@"; do
            if ! c=$(checks "$n") || grep -q '^pending ' <<<"$c"; then
                left=$((left + 1))
            fi
        done
        [ "$left" -eq 0 ] && break
        sleep 240
    done
fi

query='query($n:Int!){repository(owner:"vimeo",name:"psalm"){pullRequest(number:$n){
  reviewThreads(first:100){nodes{isResolved}}}}}'

for n in "$@"; do
    pr=$(gh pr view "$n" --repo "$repo" --json state,isDraft,mergeable \
        --jq '"\(.state)\(if .isDraft then " draft" else "" end) \(.mergeable)"' 2>/dev/null) || pr="NOT READ"
    if c=$(checks "$n"); then
        fail=$(awk '$1 == "fail" { sub(/^fail /, ""); print }' <<<"$c" | sort -u | tr '\n' ',')
        pending=$(grep -c '^pending ' <<<"$c")
    else
        fail="NOT READ"
        pending="?"
    fi
    threads=$(gh api graphql -f query="$query" -F n="$n" \
        --jq '[.data.repository.pullRequest.reviewThreads.nodes[] | select(.isResolved | not)] | length' 2>/dev/null) \
        || threads="?"
    echo "#$n $pr fail=[${fail%,}] pending=$pending unresolved=$threads"
done
