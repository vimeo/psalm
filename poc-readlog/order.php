<?php
$a = json_decode(file_get_contents($argv[1]), true); $b = json_decode(file_get_contents($argv[2]), true);
$diffUnits = 0; $onlyA = 0; $onlyB = 0; $pairs = 0; $kinds = []; $ex = []; $classes = [];
foreach ($a['reads'] as $u => $ka) {
    $kb = $b['reads'][$u] ?? [];
    $oa = array_diff($ka, $kb); $ob = array_diff($kb, $ka);
    $pairs += count(array_unique([...$ka, ...$kb]));
    if ($oa || $ob) { $diffUnits++; if (count($ex) < 5) $ex[] = basename($u) . ': fwd-only=' . implode(',', array_slice($oa, 0, 3)) . ' rev-only=' . implode(',', array_slice($ob, 0, 3)); }
    $onlyA += count($oa); $onlyB += count($ob);
    foreach ([...$oa, ...$ob] as $k) { $kind = substr($k, 0, strpos($k, ':')); $kinds[$kind] = ($kinds[$kind] ?? 0) + 1; $classes[$k] = ($classes[$k] ?? 0) + 1; }
}
printf("units=%d, units whose read set depends on the order=%d (%.0f%%); keys only in forward=%d, only in reverse=%d, of %d (unit,key) pairs (%.1f%%)\n", count($a['reads']), $diffUnits, 100 * $diffUnits / count($a['reads']), $onlyA, $onlyB, $pairs, 100 * ($onlyA + $onlyB) / $pairs);
echo 'by kind: ' . json_encode($kinds) . "\n"; arsort($classes);
echo 'most order-dependent keys: '; $i = 0; foreach ($classes as $k => $n) { echo "$k=$n "; if (++$i >= 10) break; } echo "\n";
foreach ($ex as $e) echo "  $e\n";
