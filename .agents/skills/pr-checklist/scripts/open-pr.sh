#!/usr/bin/env bash
# Checks that no issue is taken, pushes the branch to your fork and opens the PR. Commit first.
# usage: open-pr.sh <worktree> "<title>" <body-file> [<comment-file>]
#        BASE=6.x open-pr.sh ... for another base branch
# exit 0: opened; 1: an issue is taken; 2: not checked; 3: anything else.
set -uo pipefail

gate=$(cd -- "$(dirname -- "$0")" && pwd)/other-pr.sh
repo=vimeo/psalm
base=${BASE:-master}

stop() {
    echo "open-pr.sh FAILED: $2" >&2
    exit "$1"
}

absolute() {
    [ -s "$1" ] || return 1
    echo "$(cd -- "$(dirname -- "$1")" && pwd)/$(basename -- "$1")"
}

[ $# -eq 3 ] || [ $# -eq 4 ] || stop 3 'usage: open-pr.sh <worktree> "<title>" <body-file> [<comment-file>]'
title=$2
body=$(absolute "$3") || stop 3 "no or empty body file $3; nothing was pushed"
comment=""
if [ $# -eq 4 ]; then
    comment=$(absolute "$4") || stop 3 "no or empty comment file $4; nothing was pushed"
fi

cd -- "$1" || stop 3 "no worktree $1"
branch=$(git symbolic-ref --short HEAD) || stop 3 "detached HEAD"
case $branch in
    master | 6.x) stop 3 "refusing to open a PR from $branch" ;;
esac
changed=$(git status --porcelain --untracked-files=no) || stop 3 "git status"
new=$(git ls-files --others --exclude-standard -- src tests docs stubs dictionaries) || stop 3 "git ls-files"
[ -z "$changed$new" ] || stop 3 "uncommitted files, commit them first:
$changed
$new"

fork=$(gh api user --jq .login) || stop 3 "gh api user"
[ "$fork" != vimeo ] || stop 3 "no fork to push to"
remote=$(git remote -v | awk -v repo="github.com[:/]$fork/psalm([.]git)?$" \
    '$3 == "(push)" && tolower($2) ~ tolower(repo) { print $1; exit }')
[ -n "$remote" ] || stop 3 "no git remote for the fork $fork/psalm; add it first"

upstream=$(git remote -v | awk '$3 == "(fetch)" && tolower($2) ~ /github.com[:\/]vimeo\/psalm([.]git)?$/ { print $1; exit }')
[ -n "$upstream" ] || stop 3 "no git remote for $repo"
git fetch -q "$upstream" "$base" || stop 3 "git fetch $upstream $base"
ahead=$(git rev-list --count "FETCH_HEAD..HEAD") || stop 3 "git rev-list"
[ "$ahead" -gt 0 ] || stop 3 "no commit ahead of $upstream/$base"

keyword='(close[sd]?|fix(es|ed)?|resolve[sd]?|refs?|related to|part of|addresses):?[[:space:]]+'
ref='((vimeo/psalm)?#|https://github[.]com/vimeo/psalm/issues/)[0-9]+'
issues=$({
    grep -ioE "(^|[^[:alpha:]])$keyword($ref([[:space:]]*(,|and|&)[[:space:]]*)?)+" "$body" \
        | grep -oE '(#|issues/)[0-9]+' | grep -oE '[0-9]+'
    grep -oE '#[0-9]{3,}' <<<"$title" | grep -oE '[0-9]+'
    tr '/-' '\n\n' <<<"$branch" | grep -xE '[0-9]{4,5}'
} | sort -un)

if [ -n "$issues" ]; then
    # shellcheck disable=SC2086
    bash "$gate" $issues
    case $? in
        0) ;;
        1) stop 1 "an issue is taken; nothing was pushed" ;;
        *) stop 2 "other-pr.sh could not check; nothing was pushed" ;;
    esac
else
    echo "no issue named by the body, title or branch: other-pr.sh skipped"
fi

if [ -n "${DRY_RUN:-}" ]; then
    echo "dry run: would push $branch to $remote and open a PR from $fork:$branch into $base; issues:" $issues
    exit 0
fi

git push -q "$remote" "HEAD:refs/heads/$branch" || stop 3 "push rejected; no PR was opened"
output=$(gh pr create --repo "$repo" --base "$base" --head "$fork:$branch" --title "$title" --body-file "$body") \
    || stop 3 "gh pr create failed; the branch is pushed, no PR was opened"
url=$(grep -oE "https://github[.]com/$repo/pull/[0-9]+" <<<"$output" | tail -1)
[ -n "$url" ] || stop 3 "gh pr create printed no PR URL; check whether a PR exists"
echo "$url"
if [ -n "$comment" ]; then
    gh pr comment "$url" --body-file "$comment" || stop 3 "$url is open, but its comment failed"
fi
