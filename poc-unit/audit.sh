#!/bin/bash
# The four runs of the audit, and their comparison with the forward run.
# usage: audit.sh <psalm checkout> <project dir> <config> <out dir> [sample of the isolated run] [orders]
set -u
here=$(cd "$(dirname "$0")" && pwd)
engine=$1; project=$2; config=$3; out=$4; sample=${5:-0}; orders=${6:-"forward reverse shuffle:1 isolated"}
for order in $orders; do
    name=${order%%:*}
    "$here/run.sh" "$engine" "$project" "$config" "$out/$name" PSALM_UNITLOG="$out/$name/log" PSALM_UNIT_ORDER="$order" PSALM_UNIT_SAMPLE="$sample"
done
cd "$out" || exit 1
for name in reverse shuffle; do [ -d $name ] && php "$here/report-diff.php" forward/report.json $name/report.json 3 | cut -c1-400; done
others=(); for name in reverse shuffle isolated; do [ -d $name ] && others+=("$name/log"); done
php "$here/compare.php" forward/log "${others[@]}" | awk '$2>0 || /against/'
