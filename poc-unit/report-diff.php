<?php
ini_set("memory_limit", "-1");

// Compares two JSON reports: byte for byte, then as multisets of issues (every field, taint traces included).
// usage: php report-diff.php <report.json> <report.json> [<shown>]

// the traces name the stubs of the engine, by the path of its checkout
$read = static fn(string $path): string => preg_replace('~"[^"]*?\\\\/(stubs\\\\/[^"]*\.phpstub")~', '"$1', file_get_contents($path));
[$a, $b] = [$read($argv[1]), $read($argv[2])];
$shown = (int) ($argv[3] ?? 5);

if ($a === $b) {
    printf("identical bytes, %d issues\n", count(json_decode($a, true, 512, JSON_THROW_ON_ERROR)));
    exit(0);
}

$count = static function (string $json): array {
    $issues = [];
    foreach (json_decode($json, true, 512, JSON_THROW_ON_ERROR) as $issue) {
        $key = json_encode($issue);
        $issues[$key] = ($issues[$key] ?? 0) + 1;
    }

    return $issues;
};
[$a, $b] = [$count($a), $count($b)];
$missing = array_filter($a, static fn(int $n, string $key): bool => $n > ($b[$key] ?? 0), ARRAY_FILTER_USE_BOTH);
$added = array_filter($b, static fn(int $n, string $key): bool => $n > ($a[$key] ?? 0), ARRAY_FILTER_USE_BOTH);

if ($missing === [] && $added === []) {
    printf("same issues in another order, %d issues\n", array_sum($a));
    exit(0);
}

printf("DIFFERENT: %d issues only in the first, %d only in the second, of %d and %d\n", count($missing), count($added), array_sum($a), array_sum($b));
foreach (['-' => $missing, '+' => $added] as $sign => $issues) {
    foreach (array_slice(array_keys($issues), 0, $shown) as $issue) {
        $issue = json_decode($issue, true);
        printf("  %s %s:%d:%d %s %s\n", $sign, $issue['file_name'], $issue['line_from'], $issue['column_from'], $issue['type'], substr($issue['message'], 0, 300));
        if (($issue['taint_trace'] ?? null) !== null) {
            echo '      trace: ' . implode(' -> ', array_map(static fn(array $n): string => $n['label'] ?? '?', $issue['taint_trace'])) . "\n";
        }
    }
}
exit(1);
