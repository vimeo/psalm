#!/usr/bin/env bash
# usage: other-pr.sh <issue>...
# exit 0: no open PR and no assignee; 1: an issue is taken; 2: not checked
set -uo pipefail

repo=vimeo/psalm

fail() {
    echo "NOT CHECKED: $*" >&2
    exit 2
}

[ $# -gt 0 ] || fail "usage: other-pr.sh <issue>..."
me=$(gh api user --jq .login) || fail "gh api user"

query='query($n:Int!,$endCursor:String){repository(owner:"vimeo",name:"psalm"){issue(number:$n){
  assignees(first:10){nodes{login}}
  timelineItems(first:100,after:$endCursor,itemTypes:[CROSS_REFERENCED_EVENT,CONNECTED_EVENT]){
    pageInfo{hasNextPage endCursor}
    nodes{... on CrossReferencedEvent{source{...pr}} ... on ConnectedEvent{subject{...pr}}}}}}}
fragment pr on PullRequest{number state isDraft createdAt title author{login} repository{nameWithOwner}}'

taken=0
for n in "$@"; do
    n=${n#\#}
    [[ $n =~ ^[0-9]+$ ]] || fail "not an issue number: $n"

    linked=$(gh api graphql --paginate -f query="$query" -F n="$n" --jq '
        .data.repository.issue
        | (.assignees.nodes[] | ["ASSIGNED", .login] | @tsv),
          (.timelineItems.nodes[] | (.source // .subject)
           | select(.number != null and .repository.nameWithOwner == "'"$repo"'")
           | [.state, .number, (.author.login // "ghost"), .createdAt[:10],
              (if .isDraft then "draft " else "" end), .title] | @tsv)') \
        || fail "timeline of #$n"

    # a PR that names the issue without a cross-reference event
    found=$(gh pr list --repo "$repo" --state open --limit 100 --search "$n in:title,body" \
        --json number,state,author,createdAt,isDraft,title --jq '
        .[] | [.state, .number, (.author.login // "ghost"), .createdAt[:10],
               (if .isDraft then "draft " else "" end), .title] | @tsv') \
        || fail "search for #$n"

    printf '%s\n%s\n' "$linked" "$found" | awk -F'\t' -v me="$me" -v issue="$n" '
        $1 == "ASSIGNED" && $2 != me && !seen["a" $2]++ { print "TAKEN #" issue ": assigned to " $2; taken = 1 }
        $1 !~ /^(OPEN|MERGED|CLOSED)$/ || seen[$2]++ { next }
        { pr = "#" $2 " by " $3 " (" $5 "opened " $4 "): " $6 }
        $1 == "OPEN" { print ($3 == me ? "OWN   #" : "TAKEN #") issue ": " pr; taken = 1; next }
        $3 != me { print "note  #" issue ": " tolower($1) " " pr }
        END { exit taken }'
    case $? in
        0) echo "free  #$n" ;;
        1) taken=1 ;;
        *) fail "reading the PRs of #$n" ;;
    esac
done

exit "$taken"
