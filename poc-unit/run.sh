#!/bin/bash
# usage: run.sh <psalm checkout> <project dir> <config> <out dir> [VAR=value...]
# One Psalm process at a time on this machine. The JSON report goes to <out dir>/report.json.
set -u
engine=$1; project=$2; config=$3; out=$4; shift 4
lock=${PSALM_LOCK:-/tmp/psalm-self-analysis.lock}
rm -rf "$out"; mkdir -p "$out"
cd "$project" || exit 1
env "$@" lockf -k "$lock" /usr/bin/time -l php "$engine/psalm" -c "$config" --threads=1 --scan-threads=1 \
    --memory-limit="${PSALM_MEM:-4G}" --no-cache --no-progress --show-info=true --output-format=json \
    > "$out/report.json" 2> "$out/stderr"
code=$?
awk '/ real /{r=$1; u=$3} /maximum resident/{m=$1} END{printf "wall %ss user %ss rss %dMB", r, u, m/1048576}' "$out/stderr"
echo " exit $code $(basename "$out")"
