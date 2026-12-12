#!/usr/bin/env bash
# One line per PR: state, mergeability, failing and pending checks, unresolved review threads.
# usage: status.sh [--wait] <pr>...
# --wait first polls until no check of any PR is pending (run it in the background). It gives up on
# checks that can't be read 5 times in a row. POLL=<seconds> between polls (default 240).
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
    unread_polls=0
    while :; do
        pending=0
        unread=0
        for n in "$@"; do
            if ! c=$(checks "$n"); then
                unread=1
            elif grep -q '^pending ' <<<"$c"; then
                pending=1
            fi
        done
        if [ "$unread" -eq 1 ]; then
            unread_polls=$((unread_polls + 1))
        else
            unread_polls=0
        fi
        [ "$pending" -eq 1 ] || [ "$unread" -eq 1 ] || break
        # an unreadable PR must not end the wait for the pending ones
        [ "$pending" -eq 1 ] || [ "$unread_polls" -lt 5 ] || break
        sleep "${POLL:-240}"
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
