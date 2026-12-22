#!/bin/bash
# The audit of every fixture (or those named), with only the kinds that differ, and the reports in the three orders.
# usage: fixtures.sh <out dir> [fixture...]
here=$(cd "$(dirname "$0")" && pwd); out=$1; shift
[ $# -eq 0 ] && set -- $(ls "$here/fixtures")
for f in "$@"; do
    echo "===== $f"
    "$here/audit.sh" "$(dirname "$here")" "$here/fixtures/$f" psalm.xml "$out/$f" | grep -v '^wall\|statics\|^isolated: '
done
