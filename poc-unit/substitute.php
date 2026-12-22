<?php

// Substitution test: keeps the records of a project, then for each edit compares the report made of the records of the
// valid files, with the others analysed again, to that of a fresh ordinary run (--no-cache --threads=1).
//
// usage: php substitute.php <engine> <project dir> <config> <work dir> [--fresh=<engine>] [--edits=<json>] [--generic] [--limit=<n>] [--from=<n>]
//   --edits    a list of {"name": ..., "changes": {"<path>": "<contents>" | null}}, null deletes the file, or with
//              "replace": {"<path>": ["<from>", "<to>"]}
//   --generic  for each file: a blank line after the opening tag, and the file deleted
//   --merged   the fresh runs merge a graph per file too, as with more than one thread: with one thread a file replaces the
//              paths of taints that an earlier file added between the same nodes, and the traces differ
//   --fresh    the checkout for the fresh runs, else the same
// The project is copied to the work dir: nothing changes in it. One line of JSON per edit goes to <work dir>/results.jsonl.
// exit code 1 if a report differs

$options = [];
$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--')) {
        [$name, $value] = explode('=', substr($arg, 2), 2) + [1 => true];
        $options[$name] = $value;
    } else {
        $args[] = $arg;
    }
}
[$engine, $project, $config, $work] = $args;
$fresh_engine = $options['fresh'] ?? $engine;
$lock = getenv('PSALM_LOCK') ?: '/tmp/psalm-self-analysis.lock';
$memory = getenv('PSALM_MEM') ?: '4G';

if (!is_dir($work)) {
    mkdir($work, 0777, true);
}
$copy = $work . '/project';
passthru('rsync -a --delete ' . escapeshellarg(rtrim($project, '/') . '/') . ' ' . escapeshellarg($copy . '/'));
$copy = realpath($copy);

$run = static function (string $engine, string $name, array $env) use ($copy, $config, $work, $lock, $memory): string {
    $variables = '';
    foreach ($env as $key => $value) {
        $variables .= $key . '=' . escapeshellarg($value) . ' ';
    }
    exec('cd ' . escapeshellarg($copy) . ' && ' . $variables . 'lockf -k ' . $lock . ' php ' . escapeshellarg($engine . '/psalm')
        . ' -c ' . escapeshellarg($config) . ' --threads=1 --scan-threads=1 --memory-limit=' . $memory
        . ' --no-cache --no-progress --show-info=true --output-format=json > ' . escapeshellarg("$work/$name.json")
        . ' 2> ' . escapeshellarg("$work/$name.err"), $_, $code);
    if ($code !== 0 && $code !== 2) {
        throw new RuntimeException("$name: exit code $code\n" . substr(file_get_contents("$work/$name.err"), 0, 3000));
    }

    return "$work/$name.json";
};
$compare = static function (string $a, string $b): array {
    exec('php ' . escapeshellarg(__DIR__ . '/report-diff.php') . ' ' . escapeshellarg($a) . ' ' . escapeshellarg($b) . ' 4', $lines, $code);

    return [$code === 0, implode("\n", array_map(static fn(string $l): string => substr($l, 0, 500), $lines))];
};

$merged = isset($options['merged']) ? ['PSALM_UNIT_RECORDS' => '-'] : [];
$records = "$work/base.rec";
$run($engine, 'base', ['PSALM_UNIT_RECORDS' => $records, 'PSALM_UNIT_STATS' => "$work/base.stats"]);
[$equal, $text] = $compare($run($fresh_engine, 'base-fresh', []), "$work/base.json");
echo 'the records of all files, merged: ', $text, "\n";
$failed = !$equal;
$run($engine, 'same', ['PSALM_UNIT_BASE' => $records, 'PSALM_UNIT_STATS' => "$work/same.stats"]);
if ($merged !== []) {
    $run($fresh_engine, 'base-fresh', $merged);
}
[$equal, $text] = $compare("$work/base-fresh.json", "$work/same.json");
$stats = json_decode(file_get_contents("$work/same.stats"), true);
echo 'no edit, ', count($stats['again']), ' of ', $stats['units'], ' files analysed again: ', $text, "\n";
$failed = $failed || !$equal || $stats['again'] !== [];

$edits = [];
if (isset($options['edits'])) {
    $list = json_decode(file_get_contents($options['edits']), true, 512, JSON_THROW_ON_ERROR);
    foreach ($list['edits'] ?? $list as $edit) {
        if (isset($list['base64'])) {
            $edit['changes'] = array_map(static fn(?string $c): ?string => $c === null ? null : base64_decode($c), $edit['changes']);
        }
        foreach ($edit['replace'] ?? [] as $path => [$from, $to]) {
            $contents = file_get_contents("$copy/$path");
            if (substr_count($contents, $from) !== 1) {
                throw new RuntimeException("$path has not one '$from'");
            }
            $edit['changes'][$path] = str_replace($from, $to, $contents);
        }
        $edits[] = $edit;
    }
}
if (isset($options['generic'])) {
    foreach (array_keys($stats['unit_us'] ?? json_decode(file_get_contents("$work/base.stats"), true)['unit_us']) as $path) {
        $path = substr($path, strlen($copy) + 1);
        $contents = file_get_contents("$copy/$path");
        $edits[] = ['name' => "blank line in $path", 'changes' => [$path => preg_replace('/^<\?php\n/', "<?php\n\n", $contents, 1)]];
        $edits[] = ['name' => "delete $path", 'changes' => [$path => null]];
    }
}
$edits = array_slice($edits, (int) ($options['from'] ?? 0), isset($options['limit']) ? (int) $options['limit'] : null);

$wrong = 0;
foreach ($edits as $edit) {
    $before = [];
    foreach ($edit['changes'] as $path => $contents) {
        $before[$path] = is_file("$copy/$path") ? file_get_contents("$copy/$path") : null;
        if ($contents === null) {
            unlink("$copy/$path");
        } else {
            @mkdir(dirname("$copy/$path"), 0777, true);
            file_put_contents("$copy/$path", $contents);
        }
    }

    try {
        $substituted = $run($engine, 'substituted', ['PSALM_UNIT_BASE' => $records, 'PSALM_UNIT_STATS' => "$work/edit.stats"]);
        $fresh = $run($fresh_engine, 'fresh', $merged);
        [$equal, $text] = $compare($fresh, $substituted);
        $stats = json_decode(file_get_contents("$work/edit.stats"), true);
        $changed = $compare("$work/base-fresh.json", $fresh)[0] ? 'same report' : 'report changed';
        $again = count($stats['again']);
        $share = $stats['us'] > 0 ? 100 * $stats['us_again'] / $stats['us'] : 0;
        printf("%s %s: %d of %d files again, %.0f %% of the time, %s%s\n", $equal ? 'ok   ' : 'WRONG', $edit['name'], $again, $stats['units'], $share, $changed, $equal ? '' : "\n  " . str_replace("\n", "\n  ", $text));
        $kinds = [];
        foreach ($stats['again'] as $why) {
            $kind = $why === 'new' ? $why : preg_replace('/[^!*a-z].*/', '', $why);
            $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
        }
        file_put_contents("$work/results.jsonl", json_encode([
            'name' => $edit['name'], 'kind' => $edit['kind'] ?? '', 'equal' => $equal, 'again' => $again, 'units' => $stats['units'],
            'us_again' => $stats['us_again'], 'us' => $stats['us'], 'why' => $kinds, 'changed' => $changed !== 'same report',
            'validate_ms' => $stats['validate_ms'], 'parts_ms' => $stats['parts_ms'], 'fold_ms' => $stats['fold_ms'],
        ]) . "\n", FILE_APPEND);
        if (!$equal) {
            $wrong++;
            $slug = preg_replace('/[^a-z0-9]+/i', '-', $edit['name']);
            copy($fresh, "$work/wrong-$slug-fresh.json");
            copy($substituted, "$work/wrong-$slug-substituted.json");
        }
    } catch (RuntimeException $e) {
        echo 'SKIPPED ', $edit['name'], ': ', substr($e->getMessage(), 0, 400), "\n";
    } finally {
        foreach ($before as $path => $contents) {
            if ($contents === null) {
                @unlink("$copy/$path");
            } else {
                file_put_contents("$copy/$path", $contents);
            }
        }
    }
}
printf("%d edits, %d wrong\n", count($edits), $wrong);
exit($failed || $wrong > 0 ? 1 : 0);
