#!/bin/bash
# The gate of a fix: the report of an ordinary forward run equals that of the base, with taint analysis and without.
# usage: gate.sh <base checkout> <project dir> <out dir> [config...]
here=$(cd "$(dirname "$0")" && pwd)
base=$1; project=$2; out=$3; shift 3
[ $# -eq 0 ] && set -- taint.xml notaint.xml
failed=0
for config in "$@"; do
    name=${config%.xml}
    [ -s "$out/base-$name/report.json" ] || "$here/run.sh" "$base" "$project" "$config" "$out/base-$name"
    "$here/run.sh" "$(dirname "$here")" "$project" "$config" "$out/gate-$name"
    php "$here/report-diff.php" "$out/base-$name/report.json" "$out/gate-$name/report.json" 4 | cut -c1-400
    [ "${PIPESTATUS[0]}" -eq 0 ] || failed=1
done
exit $failed
