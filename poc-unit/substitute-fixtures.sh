#!/bin/bash
# The substitution test of every fixture (or those named): the edits of its edits.json, and the generic ones.
# usage: substitute-fixtures.sh <work dir> [fixture...]
here=$(cd "$(dirname "$0")" && pwd); work=$1; shift
[ $# -eq 0 ] && set -- $(ls "$here/fixtures")
for f in "$@"; do
    echo "===== $f"
    edits=(); [ -f "$here/fixtures/$f/edits.json" ] && edits=("--edits=$here/fixtures/$f/edits.json")
    php "$here/substitute.php" "$(dirname "$here")" "$here/fixtures/$f" psalm.xml "$work/$f" --generic "${edits[@]}"
done
