<?php

declare(strict_types=1);

const MB_FAIL_PCT = 5.0;
const WALL_WARN_PCT = 10.0;
/** Applies to the wall times summed over the projects that ran on both sides. */
const TOTAL_WALL_WARN_PCT = 5.0;
/**
 * Head timeout or memory crash fails only if base used under this share of the limit hit (else warn); any other
 * head crash fails. When the PR changes composer.json, MB and wall deltas cannot fail the check.
 */
const LIMIT_HEADROOM = 0.5;
const EXAMPLES_PER_LIST = 10;
/** Locations listed per group of identical in-place changes. */
const LOCATIONS_PER_CHANGE = 10;
/** Cap on a message in summary.json; the report shortens class names and trims messages further. */
const MESSAGE_CHARS = 2_000;
const STATUSES = ['ok', 'crash', 'timeout', 'error'];
/** 'skip' (💥, base not ok, not comparable) counts as warn overall. */
const VERDICT_RANK = ['pass' => 0, 'skip' => 1, 'warn' => 1, 'fail' => 2];

/**
 * @param array<mixed> $plan
 * @return array{
 *     verdict: string, deps_changed: bool, total_wall_delta: ?float, projects: array<string, array<string, mixed>>
 * }
 */
function compareAll(array $plan, string $inDir, bool $depsChanged): array
{
    $projects = [];
    foreach ($plan['jobs'] as $job) {
        foreach ($job['projects'] as $name) {
            $dir = "{$inDir}/perf-{$job['job']}";
            $base = loadResult("{$dir}/base/{$name}.json");
            $head = loadResult("{$dir}/head/{$name}.json");
            $judged = withPluginWarnings(judgeProject($base, $head, $plan, $name, $depsChanged), $base, $head);
            if ($base['status'] === 'ok' && $head['status'] === 'ok') {
                $judged = withIssueDiff($judged, $dir, $name);
            }

            $projects[$name] = [
                'job' => $job['job'],
                'source' => $plan['sources'][$name] ?? null,
                'base' => slim($base),
                'head' => slim($head),
            ] + $judged;
        }
    }

    $worst = max(array_map(static fn(array $p): int => VERDICT_RANK[$p['verdict']], $projects) ?: [1]);
    $totalWall = totalWallDelta($projects);
    if (!$depsChanged && $totalWall !== null && $totalWall > TOTAL_WALL_WARN_PCT) {
        $worst = max($worst, VERDICT_RANK['warn']);
    }

    return [
        'verdict' => ['pass', 'warn', 'fail'][$worst],
        'deps_changed' => $depsChanged,
        'total_wall_delta' => $totalWall,
        'projects' => $projects,
    ];
}

/**
 * Change of the wall times summed over the projects that ran on both sides; null when there are none.
 *
 * @param array<string, array<string, mixed>> $projects
 */
function totalWallDelta(array $projects): ?float
{
    $base = $head = 0.0;
    foreach ($projects as $p) {
        if ($p['base']['status'] === 'ok' && $p['head']['status'] === 'ok') {
            $base += (float) $p['base']['wall'];
            $head += (float) $p['head']['wall'];
        }
    }

    return pctDelta($base, $head);
}

/** @return array<string, mixed> */
function loadResult(string $file): array
{
    try {
        $r = readJsonFile($file);
    } catch (RuntimeException $e) {
        return ['status' => 'missing', 'reason' => is_file($file) ? $e->getMessage() : 'no result file'];
    }

    if (($bad = invalidField($r)) !== null) {
        return ['status' => 'missing', 'reason' => "invalid result ({$bad})"];
    }

    return $r;
}

/** Field types compare consumes ("?" allows absent or null). */
const RESULT_FIELD_TYPES = [
    'reason' => '?string',
    'memory_crash' => '?bool',
    'psalm_mb' => '?number',
    'max_rss_kb' => '?number',
    'wall' => '?number',
    'cpu' => '?number',
    'exit_code' => '?int',
    'issue_count' => '?int',
    'log_tail' => '?string',
    'plugin_warning' => '?string',
];

function isType(mixed $v, string $type): bool
{
    return ($v === null && $type[0] === '?') || match (ltrim($type, '?')) {
        'int' => is_int($v),
        'number' => is_int($v) || is_float($v),
        'string' => is_string($v),
        'bool' => is_bool($v),
    };
}

/**
 * First invalid field name, or null.
 *
 * @param array<mixed> $r
 */
function invalidField(array $r): ?string
{
    if (($r['schema'] ?? null) !== 1 || !in_array($r['status'] ?? null, STATUSES, true)) {
        return 'schema or status';
    }

    foreach (RESULT_FIELD_TYPES as $key => $type) {
        if (!isType($r[$key] ?? null, $type)) {
            return $key;
        }
    }

    $runs = $r['runs'] ?? [];
    if (!is_array($runs) || !array_is_list($runs)) {
        return 'runs';
    }

    foreach ($runs as $run) {
        if (!is_array($run) || !isType($run['wall'] ?? null, 'number') || !isType($run['cpu'] ?? null, '?number')) {
            return 'runs';
        }
    }

    if ($r['status'] === 'ok' && !(isType($r['psalm_mb'] ?? null, 'number') && isType($r['wall'] ?? null, 'number'))) {
        return 'ok without psalm_mb or wall';
    }

    return null;
}

/**
 * @param array<string, mixed> $r
 * @return array<string, mixed>
 */
function slim(array $r): array
{
    $keys = ['status', 'reason', 'memory_crash', 'psalm_mb', 'max_rss_kb', 'wall', 'cpu', 'exit_code', 'issue_count',
        'log_tail', 'plugin_warning'];

    return array_intersect_key($r, array_flip($keys)) + ['runs' => count($r['runs'] ?? [])];
}

/**
 * @param array<string, mixed> $base
 * @param array<string, mixed> $head
 * @param array<mixed> $plan
 * @return array{verdict: string, notes: list<string>, mb_delta: ?float, wall_delta: ?float}
 */
function judgeProject(array $base, array $head, array $plan, string $name, bool $depsChanged): array
{
    $verdict = static fn(string $v, string ...$notes): array => [
        'verdict' => $v,
        'notes' => $notes,
        'mb_delta' => null,
        'wall_delta' => null,
    ];
    foreach (['base' => $base, 'head' => $head] as $side => $r) {
        if (in_array($r['status'], ['missing', 'error'], true)) {
            return $verdict('warn', "{$side}: " . ($r['reason'] ?? $r['status']));
        }
    }

    if ($base['status'] !== 'ok') {
        $note = 'base ' . failureText($base) . ($head['status'] === 'ok' ? '' : ', head ' . failureText($head));

        return $verdict('skip', $note);
    }

    if ($head['status'] !== 'ok') {
        return $verdict(...headFailure($base, $head, $plan, $name));
    }

    return judgeMetrics($base, $head, $depsChanged);
}

/**
 * A plugin that could not do its work leaves the run ok, but what was measured is not the whole analysis.
 *
 * @param array{verdict: string, notes: list<string>, mb_delta: ?float, wall_delta: ?float} $judged
 * @param array<string, mixed> $base
 * @param array<string, mixed> $head
 * @return array{verdict: string, notes: list<string>, mb_delta: ?float, wall_delta: ?float}
 */
function withPluginWarnings(array $judged, array $base, array $head): array
{
    $warnings = array_filter([
        'base' => $base['plugin_warning'] ?? null,
        'head' => $head['plugin_warning'] ?? null,
    ]);
    if ($warnings === []) {
        return $judged;
    }

    if (count($warnings) === 2 && $warnings['base'] === $warnings['head']) {
        $warnings = ['base and head' => $warnings['head']];
    }

    // Notes are in a <summary>: GitHub renders HTML there, not Markdown, and would show the backslash of `\|`.
    foreach ($warnings as $side => $warning) {
        $html = str_replace('|', '&#124;', htmlspecialchars($warning, ENT_NOQUOTES));
        $judged['notes'][] = "{$side}: <code>{$html}</code>";
    }

    $judged['verdict'] = $judged['verdict'] === 'pass' ? 'warn' : $judged['verdict']; // 💥 and ❌ say more

    return $judged;
}

/**
 * "ran out of memory", "timed out" or "crashed (reason)" for a crash or timeout result.
 *
 * @param array<string, mixed> $r
 */
function failureText(array $r): string
{
    return match (true) {
        $r['status'] === 'timeout' => 'timed out',
        $r['memory_crash'] ?? false => 'ran out of memory',
        default => 'crashed (' . ($r['reason'] ?? 'exit ' . ($r['exit_code'] ?? '?')) . ')',
    };
}

/**
 * @param array<string, mixed> $base ok
 * @param array<string, mixed> $head crash or timeout
 * @param array<mixed> $plan
 * @return array{string, string}
 */
function headFailure(array $base, array $head, array $plan, string $name): array
{
    if ($head['status'] === 'timeout') {
        $limit = (float) $plan['timeouts'][$name];
        $baseSize = (float) $base['wall'];
        $what = 'timed out (limit %.0fs), base took %.0fs';
    } elseif ($head['memory_crash'] ?? false) {
        $limit = (float) $plan['memory_limit_mb'];
        $baseSize = (float) $base['psalm_mb'];
        $what = 'ran out of memory (limit %.0f MB), base used %.0f MB';
    } else {
        return ['fail', 'head ' . failureText($head)];
    }

    $note = 'head ' . sprintf($what, $limit, $baseSize);
    $comfortable = $baseSize < LIMIT_HEADROOM * $limit;

    return [$comfortable ? 'fail' : 'warn', $note . ($comfortable ? '' : ', already near the limit')];
}

/**
 * @param array<string, mixed> $base ok
 * @param array<string, mixed> $head ok
 * @return array{verdict: string, notes: list<string>, mb_delta: ?float, wall_delta: ?float}
 */
function judgeMetrics(array $base, array $head, bool $depsChanged): array
{
    $mb = pctDelta((float) $base['psalm_mb'], (float) $head['psalm_mb']);
    $wall = pctDelta((float) $base['wall'], (float) $head['wall']);
    $result = ['verdict' => 'pass', 'notes' => [], 'mb_delta' => $mb, 'wall_delta' => $wall];
    if ($depsChanged) {
        return $result;
    }

    if ($mb !== null && $mb > MB_FAIL_PCT) {
        $result['verdict'] = 'fail';
        $result['notes'][] = sprintf('Psalm memory %+.1f %% (limit +%.0f %%)', $mb, MB_FAIL_PCT);
    } elseif ($wall !== null && $wall > WALL_WARN_PCT) {
        $result['verdict'] = 'warn';
        $result['notes'][] = sprintf('wall time %+.1f %% (limit +%.0f %%)', $wall, WALL_WARN_PCT);
    }

    return $result;
}

function pctDelta(float $base, float $head): ?float
{
    return $base > 0.0 ? ($head - $base) / $base * 100.0 : null;
}

/**
 * Adds the issue diff; unreadable lists make it a warning.
 *
 * @param array{verdict: string, notes: list<string>, mb_delta: ?float, wall_delta: ?float} $judged
 * @return array<string, mixed>
 */
function withIssueDiff(array $judged, string $dir, string $name): array
{
    try {
        $base = readIssues("{$dir}/base/{$name}.issues.json");
        $head = readIssues("{$dir}/head/{$name}.issues.json");
    } catch (RuntimeException $e) {
        $judged['verdict'] = $judged['verdict'] === 'fail' ? 'fail' : 'warn';
        $judged['notes'][] = 'issue lists unavailable: ' . $e->getMessage();

        return $judged + ['issues' => null, 'weighted_issues' => null];
    }

    $weighted = weightedIssues($base, $head);
    if ($weighted['drift']) {
        $judged['notes'][] = 'drift: same issue count, weight changed';
    }

    return $judged + ['issues' => diffIssues($base, $head), 'weighted_issues' => $weighted];
}

/** Buckets in display order: L1..L8, always (-1), feature (-2). */
const ISSUE_BUCKETS = ['L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8', 'always', 'feature'];

// Same categories and weights as psalm-plugin-laravel's delta report, so that both reports read alike.
// Taint and dead-code issues are reported beside the weighted type issues, not inside them.
// Taint is every `Tainted*` type; dead code is the closed list below (all need --find-dead-code).
const DEAD_CODE_TYPES = [
    'UnusedClass', 'UnusedMethod', 'UnusedProperty', 'UnusedParam', 'UnusedConstructor', 'UnusedReturnValue',
    'UnusedClosureParam', 'UnusedDocblockParam', 'UnusedForeachValue', 'UnusedVariable', 'UnevaluatedCode',
    'PossiblyUnusedMethod', 'PossiblyUnusedParam', 'PossiblyUnusedProperty', 'PossiblyUnusedReturnValue',
    'UnnecessaryVarAnnotation', 'UnusedPsalmSuppress',
];
const ISSUE_CATEGORIES = ['taint', 'deadcode'];

/** `taint`, `deadcode` or `types` (everything else, strictness checks included). */
function issueCategory(string $type): string
{
    return match (true) {
        str_starts_with($type, 'Tainted') => 'taint',
        in_array($type, DEAD_CODE_TYPES, true) => 'deadcode',
        default => 'types',
    };
}

/** @param array<string, mixed> $issue */
function issueBucket(array $issue): string
{
    return match ($issue['error_level']) {
        -1 => 'always',
        -2 => 'feature',
        default => 'L' . $issue['error_level'],
    };
}

/** Type-issue weight: level for L1..L8, 10 for always, 1 for feature (the remaining strictness checks). */
function bucketWeight(string $bucket): int
{
    return match ($bucket) {
        'always' => 10,
        'feature' => 1,
        default => (int) substr($bucket, 1),
    };
}

/**
 * Type issues weighted by level; taint and dead-code issues are not weighed.
 * Informational only, never feeds a verdict. `drift`: same issue count, different weight.
 *
 * @param list<array<string, mixed>> $base
 * @param list<array<string, mixed>> $head
 * @return array{
 *     base: int, head: int, delta: int, delta_pct: ?float, drift: bool,
 *     by_level: array<string, array{base: int, head: int, delta: int}>
 * }
 */
function weightedIssues(array $base, array $head): array
{
    $counts = static fn(array $issues): array => array_count_values(array_map(
        issueBucket(...),
        array_filter($issues, static fn(array $i): bool => issueCategory($i['type']) === 'types'),
    ));
    $weight = static fn(array $counts): int => array_sum(array_map(
        static fn(string $bucket, int $n): int => bucketWeight($bucket) * $n,
        array_keys($counts),
        $counts,
    ));
    [$baseCounts, $headCounts] = [$counts($base), $counts($head)];
    $rank = array_flip(ISSUE_BUCKETS);
    $buckets = array_keys($baseCounts + $headCounts);
    usort($buckets, static fn(string $a, string $b): int => ($rank[$a] ?? 99) <=> ($rank[$b] ?? 99));
    $byLevel = [];
    foreach ($buckets as $bucket) {
        $b = $baseCounts[$bucket] ?? 0;
        $h = $headCounts[$bucket] ?? 0;
        $byLevel[$bucket] = ['base' => $b, 'head' => $h, 'delta' => $h - $b];
    }

    [$baseWeight, $headWeight] = [$weight($baseCounts), $weight($headCounts)];

    return [
        'base' => $baseWeight,
        'head' => $headWeight,
        'delta' => $headWeight - $baseWeight,
        'delta_pct' => pctDelta($baseWeight, $headWeight),
        'by_level' => $byLevel,
        'drift' => count($base) === count($head) && $baseWeight !== $headWeight,
    ];
}

/**
 * @return list<array{type: string, severity: string, file: string, line_from: int, column_from: int, message: string,
 *     error_level: int}>
 * @throws RuntimeException when the file is unreadable or not a list of normalised issues
 */
function readIssues(string $file): array
{
    $issues = readJsonFile($file);
    $types = ['type' => 'string', 'severity' => 'string', 'file' => 'string', 'line_from' => 'int',
        'column_from' => 'int', 'message' => 'string', 'error_level' => 'int'];
    $valid = array_is_list($issues);
    foreach ($issues as $issue) {
        $valid = $valid && is_array($issue);
        foreach ($types as $key => $type) {
            $valid = $valid && isType($issue[$key] ?? null, $type);
        }
    }

    return $valid ? $issues : throw new RuntimeException("{$file} is not a list of issues");
}

/**
 * @param list<array<string, mixed>> $issues
 * @return array<string, int>
 */
function tallyIssues(array $issues): array
{
    $counts = [];
    foreach ($issues as $i) {
        $key = implode(
            "\0",
            [$i['file'], $i['line_from'], $i['column_from'], $i['type'], $i['severity'], $i['message']],
        );
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }

    return $counts;
}

/**
 * One entry per surplus occurrence of each key, sorted.
 *
 * @param array<string, int> $from
 * @param array<string, int> $against
 * @return list<list<string>> exploded keys
 */
function surplus(array $from, array $against): array
{
    $keys = [];
    foreach ($from as $key => $n) {
        array_push($keys, ...array_fill(0, max(0, $n - ($against[$key] ?? 0)), $key));
    }

    sort($keys);

    return array_map(static fn(string $k): array => explode("\0", $k, 6), $keys);
}

/**
 * Issues added and removed against base. An issue that only changed in place (removed and added at the same file,
 * line and column) is reported as a change, and identical changes are grouped (see changeGroups()).
 *
 * @param list<array<string, mixed>> $base
 * @param list<array<string, mixed>> $head
 * @return array{
 *     base: int, head: int, added: int, removed: int, changed: int, unpaired_added: int, unpaired_removed: int,
 *     types: array<string, array{added: int, removed: int}>,
 *     categories: array<string, array{base: int, head: int, added: int, removed: int}>,
 *     changed_examples: list<array<string, mixed>>,
 *     added_examples: list<array<string, mixed>>, removed_examples: list<array<string, mixed>>
 * }
 */
function diffIssues(array $base, array $head): array
{
    $baseTally = tallyIssues($base);
    $headTally = tallyIssues($head);
    $added = surplus($headTally, $baseTally);
    $removed = surplus($baseTally, $headTally);
    $types = [];
    foreach (['added' => $added, 'removed' => $removed] as $kind => $list) {
        foreach ($list as $parts) {
            $types[$parts[3]] ??= ['added' => 0, 'removed' => 0];
            $types[$parts[3]][$kind]++;
        }
    }

    ksort($types);
    $categories = array_fill_keys(ISSUE_CATEGORIES, ['base' => 0, 'head' => 0, 'added' => 0, 'removed' => 0]);
    $count = static function (string $type, string $key, int $n) use (&$categories): void {
        $category = issueCategory($type);
        if (isset($categories[$category])) {
            $categories[$category][$key] += $n;
        }
    };
    foreach (['base' => $base, 'head' => $head] as $side => $issues) {
        foreach ($issues as $issue) {
            $count($issue['type'], $side, 1);
        }
    }

    foreach ($types as $type => $n) {
        $count($type, 'added', $n['added']);
        $count($type, 'removed', $n['removed']);
    }

    $byLocation = [];
    foreach (['old' => $removed, 'new' => $added] as $side => $list) {
        foreach ($list as $parts) {
            $byLocation["{$parts[0]}\0{$parts[1]}\0{$parts[2]}"][$side][] = $parts;
        }
    }

    ksort($byLocation);
    $changes = [];
    $unpaired = ['added' => [], 'removed' => []];
    foreach ($byLocation as $sides) {
        if (isset($sides['old'], $sides['new'])) {
            $changes[] = $sides;
        } else {
            array_push($unpaired['removed'], ...$sides['old'] ?? []);
            array_push($unpaired['added'], ...$sides['new'] ?? []);
        }
    }

    $example = static fn(array $p): array => [
        'file' => $p[0],
        'line' => (int) $p[1],
        'type' => $p[3],
        'severity' => $p[4],
        'message' => cutMessage($p[5]),
    ];

    return [
        'base' => count($base),
        'head' => count($head),
        'added' => count($added),
        'removed' => count($removed),
        'changed' => count($changes),
        'unpaired_added' => count($unpaired['added']),
        'unpaired_removed' => count($unpaired['removed']),
        'types' => $types,
        'categories' => $categories,
        'changed_examples' => array_slice(changeGroups($changes), 0, EXAMPLES_PER_LIST),
        'added_examples' => array_map($example, array_slice($unpaired['added'], 0, EXAMPLES_PER_LIST)),
        'removed_examples' => array_map($example, array_slice($unpaired['removed'], 0, EXAMPLES_PER_LIST)),
    ];
}

function cutMessage(string $message): string
{
    return mb_strimwidth(preg_replace('/\s+/u', ' ', $message), 0, MESSAGE_CHARS, '…');
}

/**
 * Type and message of each issue, sorted; `$self` names written `{self}`.
 *
 * @param list<list<string>> $list exploded tally keys
 * @return list<array{type: string, message: string}>
 */
function changeSide(array $list, ?string $self): array
{
    $issues = array_map(static fn(array $p): array => [
        'type' => $p[3],
        'message' => cutMessage($self === null ? $p[5] : preg_replace_callback(
            QUALIFIED_NAME_PATTERN,
            static fn(array $m): string => $m[1] === $self ? '{self}' : $m[0],
            $p[5],
        )),
    ], $list);
    sort($issues);

    return $issues;
}

/**
 * Groups in-place changes that change the same text once the class named after their file is written `{self}`:
 * `HasMany` → `HasOneOrMany` in HasMany.php and `MorphMany` → `HasOneOrMany` in MorphMany.php are one group. A group
 * shows the messages of its first change; a group of one keeps the class name.
 *
 * @param list<array{old: list<list<string>>, new: list<list<string>>}> $changes in location order
 * @return list<array{
 *     old: list<array{type: string, message: string}>, new: list<array{type: string, message: string}>,
 *     locations: list<string>, count: int
 * }>
 */
function changeGroups(array $changes): array
{
    $groups = [];
    foreach ($changes as $sides) {
        $self = pathinfo($sides['old'][0][0], PATHINFO_FILENAME);
        $old = changeSide($sides['old'], $self);
        $new = changeSide($sides['new'], $self);
        $key = serialize([
            array_column($old, 'type'),
            array_column($new, 'type'),
            array_values(array_filter(
                changeSegments(array_column($old, 'message'), array_column($new, 'message')),
                static fn(array $segment): bool => !isShared($segment),
            )),
        ]);
        $groups[$key] ??= ['old' => $old, 'new' => $new, 'locations' => [], 'count' => 0, 'first' => $sides];
        $groups[$key]['count']++;
        if (count($groups[$key]['locations']) < LOCATIONS_PER_CHANGE) {
            $groups[$key]['locations'][] = "{$sides['old'][0][0]}:{$sides['old'][0][1]}";
        }
    }

    return array_values(array_map(static function (array $g): array {
        if ($g['count'] === 1) {
            $g['old'] = changeSide($g['first']['old'], null);
            $g['new'] = changeSide($g['first']['new'], null);
        }

        unset($g['first']);

        return $g;
    }, $groups));
}
