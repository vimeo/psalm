<?php
// usage: php analyze.php reads.json
$d = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$project = array_fill_keys($d['project_files'], true);
$classFile = $d['classes'];
function pct(array $a, float $p): float { if (!$a) return 0; sort($a); return $a[(int) floor((count($a) - 1) * $p)]; }
function dist(string $label, array $a): void {
    printf("%-58s n=%d min=%d p50=%d p90=%d p99=%d max=%d mean=%.1f\n", $label, count($a), $a ? min($a) : 0, pct($a, .5), pct($a, .9), pct($a, .99), $a ? max($a) : 0, $a ? array_sum($a) / count($a) : 0);
}
$n_units = count($d['reads']);
printf("units=%d provider calls=%d project_files=%d classlikes=%d\n", $n_units, $d['calls'], count($project), count($classFile));
$perUnit = ['all' => [], 'cls' => [], 'cls_project' => [], 'cls_other' => [], 'miss' => [], 'file' => []];
$readers = []; // project file G => unit => true
$classReaders = []; // class => count
$total = 0; $bytes = 0;
foreach ($d['reads'] as $unit => $keys) {
    $c = ['all' => count($keys), 'cls' => 0, 'cls_project' => 0, 'cls_other' => 0, 'miss' => 0, 'file' => 0];
    $total += count($keys);
    foreach ($keys as $k) {
        $bytes += strlen($k);
        if ($k[0] === '!') { $c['miss']++; continue; }
        if ($k[0] === 'f') { $c['file']++; continue; }
        $cls = substr($k, 2);
        $c['cls']++;
        $classReaders[$cls] = ($classReaders[$cls] ?? 0) + 1;
        $f = $classFile[$cls] ?? null;
        if ($f !== null && isset($project[$f])) { $c['cls_project']++; if ($f !== $unit) $readers[$f][$unit] = true; }
        else $c['cls_other']++;
    }
    foreach ($c as $k => $v) $perUnit[$k][] = $v;
}
printf("total (unit,key) pairs=%d, key bytes=%d (%.1f MB as strings), as 4-byte ids=%.2f MB\n", $total, $bytes, $bytes / 1e6, $total * 4 / 1e6);
dist('keys per unit (all)', $perUnit['all']);
dist('classes per unit (existing)', $perUnit['cls']);
dist('  of which declared in project files', $perUnit['cls_project']);
dist('  of which vendor/stubs/native', $perUnit['cls_other']);
dist('missing classes per unit (negative lookups)', $perUnit['miss']);
dist('file storages per unit', $perUnit['file']);
// fan-out: readers per project file (class level)
$fan = []; foreach ($d['project_files'] as $g) $fan[] = count($readers[$g] ?? []);
dist('READS: units reading a class of project file G', $fan);
$frac = array_map(fn($x) => (int) round(100 * $x / max(1, $n_units)), $fan);
dist('  same, as % of units', $frac);
if ($d['index_files'] !== null) {
    $idx = $d['index_files'];
    $dep = function (string $g) use ($idx, $project): array {
        $res = []; $pend = [$g];
        while ($pend) { $f = array_pop($pend); if (isset($res[$f])) continue; $res[$f] = true; foreach ($idx[$f]['i'] ?? [] as $x) $pend[] = $x; }
        foreach (array_keys($res) as $f) foreach ($idx[$f]['a'] ?? [] as $x) $res[$x] = true;
        unset($res[$g]);
        return array_intersect_key($res, $project);
    };
    $ifan = []; $onlyReads = 0; $onlyIndex = 0; $both = 0; $filesWithOnlyReads = 0; $examples = [];
    foreach ($d['project_files'] as $g) {
        $i = $dep($g); $r = $readers[$g] ?? [];
        $ifan[] = count($i);
        $or = array_diff_key($r, $i); $oi = array_diff_key($i, $r);
        $onlyReads += count($or); $onlyIndex += count($oi); $both += count(array_intersect_key($r, $i));
        if ($or) { $filesWithOnlyReads++; if (count($examples) < 6) $examples[] = [basename($g), count($r), count($i), array_map('basename', array_slice(array_keys($or), 0, 3))]; }
    }
    dist('INDEX: getDependents(G) (inheritors closure + referencing)', $ifan);
    printf("pairs (G, dependent unit): both=%d only-in-reads=%d only-in-index=%d; project files with a reader the index does not name: %d of %d\n", $both, $onlyReads, $onlyIndex, $filesWithOnlyReads, count($project));
    foreach ($examples as $e) printf("  e.g. %s: readers=%d index=%d, read-only by %s\n", $e[0], $e[1], $e[2], implode(', ', $e[3]));
}
arsort($classReaders);
echo "top read classes: "; $i = 0; foreach ($classReaders as $c => $n) { printf("%s=%d ", $c, $n); if (++$i >= 8) break; } echo "\n";
if ($d['index_files'] !== null) {
    // class-level reads closed under inheritance: readers of G or of any file inheriting from G (file-level closure of the index)
    $inh = function (string $g) use ($idx): array { $res = []; $pend = [$g]; while ($pend) { $f = array_pop($pend); if (isset($res[$f])) continue; $res[$f] = true; foreach ($idx[$f]['i'] ?? [] as $x) $pend[] = $x; } return $res; };
    $cfan = []; $onlyReads = 0; $onlyIndex = 0; $both = 0; $oiExamples = [];
    foreach ($d['project_files'] as $g) {
        $r = [];
        foreach (array_keys($inh($g)) as $f) { $r += $readers[$f] ?? []; if ($f !== $g && isset($project[$f])) $r[$f] = true; }
        unset($r[$g]);
        $i = $dep($g);
        $cfan[] = count($r);
        $or = array_diff_key($r, $i); $oi = array_diff_key($i, $r);
        $onlyReads += count($or); $onlyIndex += count($oi); $both += count(array_intersect_key($r, $i));
        if ($oi && count($oiExamples) < 8) $oiExamples[] = basename($g) . ' <- ' . implode(',', array_map('basename', array_slice(array_keys($oi), 0, 3)));
    }
    dist('READS*: closed under inheritors of G', $cfan);
    dist('  same, as % of units', array_map(fn($x) => (int) round(100 * $x / max(1, $n_units)), $cfan));
    printf("READS* vs INDEX pairs: both=%d only-in-reads*=%d only-in-index=%d\n", $both, $onlyReads, $onlyIndex);
    foreach ($oiExamples as $e) echo "  only-in-index e.g. $e\n";
}
