#!/bin/bash
# The cost of recording, 5 alternating rounds. One line per run: project mode round wall cpu rss-MB
# usage: [MODES="off parts"] cost.sh <base checkout> <stripped PoC checkout> <project dir> <config> <out dir> [rounds]
# modes: base; off (the fixes, nothing recorded); reads (what each file reads); parts (the hashes of the storages); lazy
#        (reads, and the hashes of the storages read);
#        records (results kept per file, written to disk, merged); warm (base with the scan cache, primed once)
set -u
base=$1; poc=$2; project=$3; config=$4; out=$5; rounds=${6:-5}
lock=${PSALM_LOCK:-/tmp/psalm-self-analysis.lock}
mkdir -p "$out"; cd "$project" || exit 1
sed "s#<psalm #<psalm cacheDirectory=\"$out/cache\" #" "$config" > psalm.v8unit-warm.xml
one() {
    local mode=$1 round=$2 engine=$poc config=$config cache=--no-cache; shift 2
    case $mode in base) engine=$base;; warm) engine=$base; config=psalm.v8unit-warm.xml; cache=--no-diff;; esac
    case $mode in
        reads) set -- "PSALM_UNIT_READS=$out/reads";;
        lazy) set -- "PSALM_UNIT_READS=$out/reads" "PSALM_UNIT_PARTS=$out/parts-read";;
        parts) set -- "PSALM_UNIT_PARTS=$out/parts";;
        records) set -- "PSALM_UNIT_RECORDS=$out/records";;
        *) set -- "V8UNIT=1";;
    esac
    env "$@" lockf -k "$lock" /usr/bin/time -l php "$engine/psalm" -c "$config" --threads=1 --scan-threads=1 \
        --memory-limit="${PSALM_MEM:-4G}" $cache --no-progress --show-info=true --output-format=json > "$out/report.json" 2> "$out/err"
    awk -v h="$(basename "$project") $mode $round" '/ real /{r=$1; u=$3+$5} /maximum resident/{m=$1} END{printf "%s %s %.2f %d\n", h, r, u, m/1048576}' "$out/err" | tee -a "$out/times"
    cksum < "$out/report.json" >> "$out/reports-$( [ $mode = base ] || [ $mode = warm ] && echo base || echo poc)"
}
modes=(${MODES:-base off reads parts lazy records warm})
[[ " ${modes[*]} " == *" warm "* ]] && one warm prime
for ((r = 1; r <= rounds; r++)); do
    for ((i = 0; i < ${#modes[@]}; i++)); do one "${modes[(i + r) % ${#modes[@]}]}" $r; done
done
ls -l "$out/records" 2>/dev/null | awk '{print "record bytes", $5}'
rm -rf "$out/cache" "$out/records" psalm.v8unit-warm.xml
sort -u "$out/reports-base" | wc -l; sort -u "$out/reports-poc" | wc -l
