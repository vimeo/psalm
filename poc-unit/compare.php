<?php
ini_set("memory_limit", "-1");

// Compares what each unit left behind in several runs, by kind.
// usage: php compare.php [--show=<kind>[:<n>]] [--unit=<path>] <reference dir> <other dir>...
// exit code 1 if a kind other than statics differs

$show = null;
$limit = 5;
$only = null;
$dirs = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--show=')) {
        [$show, $limit] = explode(':', substr($arg, 7)) + [1 => 5];
    } elseif (str_starts_with($arg, '--unit=')) {
        $only = substr($arg, 7);
    } else {
        $dirs[] = rtrim($arg, '/');
    }
}

$load = static function (string $dir): array {
    $units = [];
    foreach (file($dir . '/units.jsonl') as $line) {
        [$unit, $kinds] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $units[$unit] = $kinds;
    }
    if (is_file($dir . '/errors')) {
        fwrite(STDERR, "$dir has errors:\n" . substr(file_get_contents($dir . '/errors'), 0, 2000) . "\n");
    }

    return $units;
};
$entries = static fn(string $dir, string $unit): array => json_decode(
    gzuncompress(file_get_contents($dir . '/' . md5($unit) . '.gz')),
    true,
    512,
    JSON_THROW_ON_ERROR,
);

$reference_dir = array_shift($dirs);
$reference = $load($reference_dir);
$failed = false;

foreach ($dirs as $dir) {
    $other = $load($dir);
    $common = array_intersect_key($reference, $other);
    printf("\n%s against %s: %d units in both, of %d and %d\n", $dir, $reference_dir, count($common), count($reference), count($other));

    if ($common === []) {
        fwrite(STDERR, "no unit in both: the runs prove nothing\n");
        exit(2);
    }

    $kinds = [];
    foreach ([...$reference, ...$other] as $unit_kinds) {
        $kinds += array_fill_keys(array_keys($unit_kinds), 0);
    }
    ksort($kinds);
    $differing = [];
    $entry_counts = $kinds;
    foreach ($common as $unit => $unit_kinds) {
        foreach ($kinds as $kind => $_) {
            $entry_counts[$kind] += $unit_kinds[$kind][0] ?? 0;
            if (($unit_kinds[$kind] ?? null) !== ($other[$unit][$kind] ?? null)) {
                $differing[$kind][] = $unit;
            }
        }
    }

    printf("  %-14s %8s %10s   %s\n", 'kind', 'units', 'entries', 'differing entries: only in the reference / only in the other');
    foreach ($kinds as $kind => $_) {
        $units = $differing[$kind] ?? [];
        $only_reference = $only_other = 0;
        $shown = [];
        foreach ($units as $unit) {
            if (!is_file($reference_dir . '/' . md5($unit) . '.gz')) {
                continue;
            }
            $a = $entries($reference_dir, $unit)[$kind] ?? [];
            $b = $entries($dir, $unit)[$kind] ?? [];
            $missing = array_diff($a, $b);
            $added = array_diff($b, $a);
            $only_reference += count($missing);
            $only_other += count($added);
            if ($show === $kind && ($only === null || $only === $unit) && count($shown) < $limit) {
                $shown[] = "    $unit\n"
                    . implode('', array_map(static fn(string $e): string => '      - ' . substr($e, 0, 600) . "\n", array_slice($missing, 0, 8)))
                    . implode('', array_map(static fn(string $e): string => '      + ' . substr($e, 0, 600) . "\n", array_slice($added, 0, 8)));
            }
        }
        printf("  %-14s %8d %10d   %d / %d\n", $kind, count($units), $entry_counts[$kind], $only_reference, $only_other);
        echo implode('', $shown);
        $failed = $failed || ($units !== [] && $kind !== 'statics');
    }
}

exit($failed ? 1 : 0);
