<?php

declare(strict_types=1);

const REPORT_MAX_BYTES = 60_000;
const DETAILS_BUDGET_BYTES = 40_000;
const LOG_TAIL_LINES = 15;
const LOG_TAIL_BYTES = 2_000;
/** Cap on an added or removed issue line, after class names are shortened. */
const EXAMPLE_CHARS = 300;
/** Unchanged text kept on each side of a change. */
const CONTEXT_CHARS = 40;
/** Cap on each side of one change. */
const CHANGE_CHARS = 300;
/** Wall changes within ±this are runner noise; a larger drop counts as an improvement. */
const WALL_NOISE_PCT = 10.0;
/** RSS changes within ±this are gray, larger ones orange; they never change the verdict. */
const RSS_REVIEW_PCT = 5.0;
const VERDICT_ICONS = ['pass' => '✅', 'warn' => '⚠️', 'fail' => '❌', 'skip' => '💥'];
/** Table and details order: most severe first. */
const VERDICT_ORDER = ['fail' => 0, 'warn' => 1, 'skip' => 2, 'pass' => 3];
const TABLE_LEGEND = "<details><summary>How to read this table</summary>\n\n"
    . "- **Memory**: Psalm's own peak figure, `threads=1`. More than +5 % fails, unless the PR changes "
    . "`composer.json`.\n"
    . '- **RSS**: peak resident memory of the process as the kernel counts it, so also what PHP allocates outside its '
    . "own memory manager. Orange past ±5 %, informational: never warns or fails.\n"
    . '- **Wall**: base and head run side by side on the same runner; ±10 % is noise. Above +10 % warns, '
    . "never fails. *re-run*: a second round was taken and the faster run of each side kept.\n"
    . '- **Issues**: head count over all categories, then $\color{red}{\textsf{+added}}$ '
    . '$\color{green}{\textsf{-removed}}$ against base.' . "\n"
    . '- **Weighted (types)**: type issues weighted by error level (levels 1–8 as is, always-errors 10, strictness '
    . "checks 1). Taint and dead-code issues are not weighed. The projects' own code is pinned and their dependencies "
    . 'resolve identically for base and head, so a change means Psalm reports more, fewer or differently serious '
    . "issues. A rise is not necessarily a regression.\n"
    . '- **Taint**: head count of `Tainted*` issues, then $\color{orange}{\textsf{+added}}$ '
    . '$\color{orange}{\textsf{-removed}}$ against base. Both are orange as either direction needs review: more can '
    . "be new detection or false positives, fewer can be fixed false positives or lost detection.\n"
    . "- **Total**: sum over the projects compared on both sides. Its wall time warns above +5 % (±5 % is noise); "
    . "the other thresholds apply per project.\n"
    . '- **Profiling**: when both sides support it, the measured runs use `--debug-performance=PATH` for the hot-files '
    . "block, which adds the same small CPU and memory cost to both sides.\n"
    . '- **Colors**: $\color{red}{\textsf{red}}$ past a fail or warn threshold (or more issues), '
    . '$\color{green}{\textsf{green}}$ an improvement past noise (or fewer issues), '
    . '$\color{orange}{\textsf{orange}}$ needs review, '
    . '$\color{gray}{\textsf{gray}}$ noise.' . "\n"
    . '- **Performance**: *regressed* if a head run crashed or timed out or a memory or wall delta is red, '
    . 'else *improved* if one is green, else *unchanged*. Its icon is the check result: ❌ fail · ⚠️ warn · '
    . "✅ pass; the icon next to each project is that project's result, 💥 = not comparable: base crashed or "
    . "timed out (counts as ⚠️).\n"
    . '- **Types** (heading): direction of the total weighted change, *increased* · *decreased* · *unchanged*. '
    . '**Taint** and **Dead code** (heading): added and removed counts, present only when non-zero. '
    . "Informational, never fails the check.\n\n"
    . '</details>';

/** Signed relative change; 'n/a' for null, '<0.01 %' when a non-zero change rounds to zero. */
function fmtPct(?float $pct, int $precision = 1): string
{
    if ($pct === null) {
        return 'n/a';
    }

    $unit = 10 ** -$precision;

    return abs($pct) > 0.0 && abs($pct) < $unit / 2
        ? sprintf('<%s %%', number_format($unit, $precision))
        : str_replace('-', '−', ($pct < 0 ? '' : '+') . number_format($pct, $precision, '.', '') . ' %');
}

/** Integer with NBSP thousands separator and explicit sign. */
function fmtSigned(int $n): string
{
    return ($n < 0 ? '−' : '+') . fmtInt(abs($n));
}

function fmtInt(int $n): string
{
    return number_format($n, 0, '', "\u{A0}");
}

/** Megabytes with one decimal and NBSP thousands separator. */
function fmtMb(float $mb): string
{
    return number_format($mb, 1, '.', "\u{A0}");
}

function inlineCode(string $text): string
{
    return '`' . str_replace('`', "'", $text) . '`';
}

/** Single-line text safe in a table cell or <summary>. */
function tableCell(string $text): string
{
    return str_replace(['|', "\n"], ['\\|', ' '], $text);
}

/**
 * GitHub math text in a color. Markdown unescapes `\\%` to LaTeX's `\%`; a bare `%` would start a LaTeX comment.
 */
function colored(string $text, string $color): string
{
    return '$\color{' . $color . '}{\textsf{' . str_replace('%', '\\\\%', $text) . '}}$';
}

/**
 * " +7.7%" in $worseColor above $worse, $betterColor below -$better, gray between; '' when it rounds to zero.
 */
function pctBadge(
    ?float $pct,
    float $worse,
    float $better,
    string $worseColor = 'red',
    string $betterColor = 'green',
): string {
    if ($pct === null || abs($pct) < 0.05) {
        return '';
    }

    $color = $pct > $worse ? $worseColor : ($pct < -$better ? $betterColor : 'gray');

    return ' ' . colored(sprintf('%+.1f%%', $pct), $color);
}

/** " +14" in red, " -36" in green; '' for zero. */
function countBadge(int $delta): string
{
    return $delta === 0
        ? ''
        : ' ' . colored(($delta > 0 ? '+' : '-') . fmtInt(abs($delta)), $delta > 0 ? 'red' : 'green');
}

/** " +9 -3" in the given colors, a side that did not move in gray; '' when nothing was added or removed. */
function addedRemovedBadge(int $added, int $removed, string $addedColor = 'red', string $removedColor = 'green'): string
{
    return $added === 0 && $removed === 0
        ? ''
        : ' ' . colored("+{$added}", $added > 0 ? $addedColor : 'gray') . ' '
            . colored("-{$removed}", $removed > 0 ? $removedColor : 'gray');
}

/**
 * " +9 -3", orange both ways: more can be a new detection or a false positive, fewer a fixed false positive or a lost
 * detection.
 *
 * @param array{added: int, removed: int} $m
 */
function taintBadge(array $m): string
{
    return addedRemovedBadge($m['added'], $m['removed'], 'orange', 'orange');
}

/**
 * Head count of taint issues with its +added/−removed badge.
 *
 * @param array<string, mixed> $p
 */
function taintCell(array $p): string
{
    $m = $p['issues']['categories']['taint'] ?? null;

    return $m === null ? '–' : fmtInt($m['head']) . taintBadge($m);
}

/**
 * Taint or dead-code counts summed over the projects with issue lists on both sides.
 *
 * @param array<string, array<string, mixed>> $projects
 * @return array{base: int, head: int, added: int, removed: int}
 */
function categoryTotals(array $projects, string $category): array
{
    $sum = ['base' => 0, 'head' => 0, 'added' => 0, 'removed' => 0];
    foreach ($projects as $p) {
        foreach ($sum as $key => $n) {
            $sum[$key] = $n + ($p['issues']['categories'][$category][$key] ?? 0);
        }
    }

    return $sum;
}

/**
 * " · Taint: +132 −0" and " · Dead code: +2 −5", each only when something was added or removed.
 *
 * @param array<string, array<string, mixed>> $projects
 */
function categoryHeading(array $projects): string
{
    $heading = '';
    foreach (['taint' => 'Taint', 'deadcode' => 'Dead code'] as $category => $label) {
        $total = categoryTotals($projects, $category);
        if ($total['added'] > 0 || $total['removed'] > 0) {
            $heading .= sprintf(' · %s: +%s −%s', $label, fmtInt($total['added']), fmtInt($total['removed']));
        }
    }

    return $heading;
}

/**
 * @param array<string, mixed> $p
 */
function isOkPair(array $p): bool
{
    return $p['base']['status'] === 'ok' && $p['head']['status'] === 'ok';
}

/**
 * Head figure plus its delta; head figure alone when base is not comparable; '–' when head has none.
 *
 * @param array<string, mixed> $p
 */
function memoryCell(array $p): string
{
    if ($p['head']['status'] !== 'ok') {
        return '–';
    }

    $cell = fmtMb((float) $p['head']['psalm_mb']);

    return isOkPair($p) ? $cell . pctBadge($p['mb_delta'], MB_FAIL_PCT, MB_FAIL_PCT) : $cell;
}

/** Badge of a peak RSS change. */
function rssBadge(float $baseKb, float $headKb): string
{
    return pctBadge(pctDelta($baseKb, $headKb), RSS_REVIEW_PCT, RSS_REVIEW_PCT, 'orange', 'orange');
}

/**
 * Head peak RSS in MB plus its delta; '–' when it was not measured.
 *
 * @param array<string, mixed> $p
 */
function rssCell(array $p): string
{
    $head = $p['head']['max_rss_kb'] ?? null;
    if ($p['head']['status'] !== 'ok' || $head === null) {
        return '–';
    }

    $base = isOkPair($p) ? $p['base']['max_rss_kb'] ?? null : null;

    return fmtMb($head / 1024) . ($base === null ? '' : rssBadge((float) $base, (float) $head));
}

/**
 * @param array<string, mixed> $p
 */
function wallCell(array $p): string
{
    if ($p['head']['status'] !== 'ok') {
        return '–';
    }

    $cell = sprintf('%.1f', $p['head']['wall']);
    if (!isOkPair($p)) {
        return $cell;
    }

    return $cell . pctBadge($p['wall_delta'], WALL_WARN_PCT, WALL_NOISE_PCT)
        . (max($p['base']['runs'], $p['head']['runs']) > 1 ? ' re-run' : '');
}

/**
 * @param array<string, mixed> $p
 */
function issuesCell(array $p): string
{
    $i = $p['issues'] ?? null;
    if ($i !== null) {
        return fmtInt($i['head']) . addedRemovedBadge($i['added'], $i['removed']);
    }

    return $p['head']['status'] === 'ok' && ($p['head']['issue_count'] ?? null) !== null
        ? fmtInt($p['head']['issue_count'])
        : '–';
}

/**
 * @param array<string, mixed> $p
 */
function weightedCell(array $p): string
{
    $w = $p['weighted_issues'] ?? null;

    return $w === null ? '–' : fmtInt($w['head']) . countBadge($w['delta']);
}

/**
 * "base → head (Δ, Δ %)"; "(=)" when unchanged.
 *
 * @param array{base: int, head: int, delta: int, delta_pct: ?float} $w
 */
function weightedSummary(array $w): string
{
    $change = $w['delta'] === 0
        ? '='
        : fmtSigned($w['delta']) . ($w['delta_pct'] === null ? '' : ', ' . fmtPct($w['delta_pct'], 2));

    return sprintf('%s → %s (%s)', fmtInt($w['base']), fmtInt($w['head']), $change);
}

/**
 * Sums over the projects compared on both sides; null when there are none.
 *
 * @param array<string, array<string, mixed>> $projects
 */
function totalRow(array $projects): ?string
{
    $mb = ['base' => 0.0, 'head' => 0.0];
    $rss = ['base' => 0.0, 'head' => 0.0];
    $wall = ['base' => 0.0, 'head' => 0.0];
    $issues = ['head' => 0, 'added' => 0, 'removed' => 0];
    $weighted = ['head' => 0, 'delta' => 0];
    $n = 0;
    foreach (array_filter($projects, isOkPair(...)) as $p) {
        $n++;
        foreach (['base', 'head'] as $side) {
            $mb[$side] += (float) $p[$side]['psalm_mb'];
            $wall[$side] += (float) $p[$side]['wall'];
        }

        // A side without RSS leaves the project out of both sums.
        if (isset($p['base']['max_rss_kb'], $p['head']['max_rss_kb'])) {
            $rss['base'] += (float) $p['base']['max_rss_kb'];
            $rss['head'] += (float) $p['head']['max_rss_kb'];
        }

        // Same head count as issuesCell(), which falls back to issue_count when the issue lists are unavailable.
        $issues['head'] += $p['issues']['head'] ?? $p['head']['issue_count'] ?? 0;
        $issues['added'] += $p['issues']['added'] ?? 0;
        $issues['removed'] += $p['issues']['removed'] ?? 0;

        foreach ($weighted as $key => $_) {
            $weighted[$key] += $p['weighted_issues'][$key] ?? 0;
        }
    }

    if ($n === 0) {
        return null;
    }

    $taint = categoryTotals($projects, 'taint');

    return '| ' . implode(' | ', [
        '**Total**',
        fmtMb($mb['head']) . pctBadge(pctDelta($mb['base'], $mb['head']), MB_FAIL_PCT, MB_FAIL_PCT),
        $rss['head'] > 0.0 ? fmtMb($rss['head'] / 1024) . rssBadge($rss['base'], $rss['head']) : '–',
        sprintf('%.1f', $wall['head'])
            . pctBadge(pctDelta($wall['base'], $wall['head']), TOTAL_WALL_WARN_PCT, TOTAL_WALL_WARN_PCT),
        fmtInt($issues['head']) . addedRemovedBadge($issues['added'], $issues['removed']),
        fmtInt($weighted['head']) . countBadge($weighted['delta']),
        fmtInt($taint['head']) . taintBadge($taint),
    ]) . " |\n";
}

/**
 * regressed / improved / unchanged, matching the red and green deltas; 'not compared' when nothing ran on both sides.
 *
 * @param array<string, array<string, mixed>> $projects
 */
function performanceWord(array $projects): string
{
    $compared = false;
    $improved = false;
    foreach ($projects as $p) {
        if ($p['base']['status'] === 'ok' && in_array($p['head']['status'], ['crash', 'timeout'], true)) {
            return 'regressed';
        }

        if (!isOkPair($p)) {
            continue;
        }

        $compared = true;
        $mb = $p['mb_delta'] ?? 0.0;
        $wall = $p['wall_delta'] ?? 0.0;
        if ($mb > MB_FAIL_PCT || $wall > WALL_WARN_PCT) {
            return 'regressed';
        }

        $improved = $improved || $mb < -MB_FAIL_PCT || $wall < -WALL_NOISE_PCT;
    }

    if (!$compared) {
        return 'not compared';
    }

    $totalWall = totalWallDelta($projects) ?? 0.0;
    if ($totalWall > TOTAL_WALL_WARN_PCT) {
        return 'regressed';
    }

    return $improved || $totalWall < -TOTAL_WALL_WARN_PCT ? 'improved' : 'unchanged';
}

/**
 * Direction of the total weighted type-issue change; null when no project has issue lists on both sides.
 *
 * @param array<string, array<string, mixed>> $projects
 */
function typesWord(array $projects): ?string
{
    $deltas = array_filter(array_map(
        static fn(array $p): ?int => $p['weighted_issues']['delta'] ?? null,
        $projects,
    ), static fn(?int $d): bool => $d !== null);
    if ($deltas === []) {
        return null;
    }

    $sum = array_sum($deltas);

    return $sum > 0 ? 'increased' : ($sum < 0 ? 'decreased' : 'unchanged');
}

/**
 * Non-zero per-level deltas, e.g. "L1 +100 · always +2".
 *
 * @param array<string, mixed> $p
 */
function levelDeltas(array $p): string
{
    $deltas = [];
    foreach ($p['weighted_issues']['by_level'] ?? [] as $label => $l) {
        if ($l['delta'] !== 0) {
            $deltas[] = str_replace('_', ' ', $label) . ' ' . fmtSigned($l['delta']);
        }
    }

    return implode(' · ', $deltas);
}

/**
 * Last lines of a log without runner checkout paths and without PHP's second copy of each error line.
 */
function logTail(string $log): string
{
    $log = (string) preg_replace(
        ['~/\S*?/psalm-(?:base|head)/~', '/^PHP (?=[A-Z][a-z]+(?: error)?:)/m', '/^([A-Z][a-z]+(?: error)?):\s+/m'],
        ['', '', '$1: '],
        $log,
    );
    $lines = array_slice(array_values(array_unique(explode("\n", trim($log)))), -LOG_TAIL_LINES);

    return str_replace('```', "'''", substr(implode("\n", $lines), -LOG_TAIL_BYTES));
}

/**
 * Details body: figures, issue diff and log tails; '' when there is nothing beyond the table.
 *
 * @param array<string, mixed> $p
 */
function detailsBody(array $p): string
{
    $parts = [];
    $i = $p['issues'] ?? null;
    if (($levels = levelDeltas($p)) !== '') {
        $parts[] = '**Weighted** ' . weightedSummary($p['weighted_issues']) . ": {$levels}";
    }

    foreach (['taint' => 'Taint', 'deadcode' => 'Dead code'] as $category => $label) {
        $m = $i['categories'][$category] ?? null;
        if ($m !== null && ($m['added'] > 0 || $m['removed'] > 0)) {
            $parts[] = sprintf(
                '**%s** %s → %s (+%s −%s)',
                $label,
                fmtInt($m['base']),
                fmtInt($m['head']),
                fmtInt($m['added']),
                fmtInt($m['removed']),
            );
        }
    }

    if ($i !== null && ($i['added'] > 0 || $i['removed'] > 0)) {
        $rows = ['| Issue type | added | removed |', '|:--|--:|--:|'];
        foreach ($i['types'] as $type => $n) {
            $rows[] = '| ' . tableCell($type) . " | {$n['added']} | {$n['removed']} |";
        }

        $parts[] = implode("\n", $rows);

        if ($i['changed'] > 0) {
            $shown = array_sum(array_column($i['changed_examples'], 'count'));
            $hunks = implode("\n\n", array_map(
                static fn(array $g): string => changeHunk($g, $p['source'] ?? null),
                $i['changed_examples'],
            ));
            $parts[] = "**Changed in place** ({$i['changed']})"
                . (str_contains($hunks, '{self}') ? '; `{self}` is the class named after the file' : '')
                . "\n\n{$hunks}"
                . ($i['changed'] > $shown ? "\n\n… and " . ($i['changed'] - $shown) . ' more' : '');
        }

        foreach (['added', 'removed'] as $kind) {
            if ($i["{$kind}_examples"] !== []) {
                $total = $i["unpaired_{$kind}"];
                $more = $total - count($i["{$kind}_examples"]);
                $items = array_map(static fn(array $e): string => '- '
                    . locationLink($p['source'] ?? null, "{$e['file']}:{$e['line']}") . ' ' . inlineCode(mb_strimwidth(
                        "{$e['type']} ({$e['severity']}): " . shortClassNames([$e['message']])[0],
                        0,
                        EXAMPLE_CHARS,
                        '…',
                    )), $i["{$kind}_examples"]);
                $parts[] = '**' . ucfirst($kind) . "** ({$total})\n\n" . implode("\n", $items)
                    . ($more > 0 ? "\n- … and {$more} more" : '');
            }
        }
    }

    $logs = [];
    foreach (['head', 'base'] as $side) {
        if (($p[$side]['log_tail'] ?? null) !== null && $p[$side]['status'] !== 'ok') {
            $logs[$side] = logTail((string) $p[$side]['log_tail']);
        }
    }

    if (count($logs) === 2 && $logs['head'] === $logs['base']) {
        $logs = ['base and head' => $logs['head']];
    }

    foreach ($logs as $side => $log) {
        $parts[] = "**{$side} log tail**\n\n```text\n{$log}\n```";
    }

    if ($parts === [] && $p['notes'] === []) {
        return '';
    }

    if (isOkPair($p)) {
        array_unshift($parts, sprintf(
            '**Memory** %s → %s MB (%s) · **Wall** %.1f → %.1f s (%s)',
            fmtMb((float) $p['base']['psalm_mb']),
            fmtMb((float) $p['head']['psalm_mb']),
            fmtPct($p['mb_delta']),
            $p['base']['wall'],
            $p['head']['wall'],
            fmtPct($p['wall_delta']),
        ));
    }

    return implode("\n\n", $parts);
}

/**
 * One hunk for a group of identical in-place changes: its locations, then a `diff` block with `@@ count type @@`,
 * the old messages as `-` lines and the new ones as `+` lines, their shared text trimmed alike.
 *
 * @param array{
 *     old: list<array{type: string, message: string}>, new: list<array{type: string, message: string}>,
 *     locations: list<string>, count: int
 * } $g
 * @param array{repo: string, ref: string}|null $source
 */
function changeHunk(array $g, ?array $source): string
{
    $issues = [...$g['old'], ...$g['new']];
    $messages = shortClassNames(array_column($issues, 'message'));
    $oldCount = count($g['old']);
    $segments = changeSegments(array_slice($messages, 0, $oldCount), array_slice($messages, $oldCount));
    $types = array_values(array_unique(array_column($issues, 'type')));
    $type = count($types) === 1 ? " {$types[0]}" : '';
    $more = $g['count'] - count($g['locations']);
    $locations = implode(' · ', [
        ...array_map(static fn(string $location): string => locationLink($source, $location), $g['locations']),
        ...($more > 0 ? ["… and {$more} more"] : []),
    ]);
    $lines = ['@@ ' . ($g['count'] === 1 ? '1 place' : "{$g['count']} places") . "{$type} @@"];
    $width = max(array_map(strlen(...), $types));
    foreach ($issues as $k => $issue) {
        $lines[] = ($k < $oldCount ? '- ' : '+ ') . ($type === '' ? str_pad("{$issue['type']}:", $width + 2) : '')
            . changeLine($segments, $k);
    }

    return "{$locations}\n\n```diff\n" . implode("\n", $lines) . "\n```";
}

/**
 * `file:line` as code, linked to that line of the analysed commit when the project is on GitHub.
 *
 * @param array{repo: string, ref: string}|null $source
 */
function locationLink(?array $source, string $location): string
{
    $code = inlineCode($location);
    if ($source === null
        || preg_match('~^(https://github\.com/[^/]+/[^/]+?)(?:\.git)?/?$~', $source['repo'], $repo) !== 1
        || preg_match('/^(.+):(\d+)$/', $location, $m) !== 1
    ) {
        return $code;
    }

    $path = implode('/', array_map(rawurlencode(...), explode('/', $m[1])));

    return "[{$code}]({$repo[1]}/blob/{$source['ref']}/{$path}#L{$m[2]})";
}

/**
 * Message $k of the segments: shared text cut to whole words around the changes, CONTEXT_CHARS or a bit more on
 * each side, so that the `-` and `+` lines are trimmed alike.
 *
 * @param list<list<string>> $segments
 */
function changeLine(array $segments, int $k): string
{
    $line = '';
    $last = count($segments) - 1;
    foreach ($segments as $s => $segment) {
        $text = $segment[$k];
        if (!isShared($segment)) {
            $line .= mb_strimwidth($text, 0, CHANGE_CHARS, '…');
            continue;
        }

        $start = contextTokens($text, false);
        $end = contextTokens($text, true);
        $line .= match (true) {
            $last === 0 => mb_strimwidth($text, 0, EXAMPLE_CHARS, '…'),
            $s === 0 => $end === $text ? $text : "…{$end}",
            $s === $last => $start === $text ? $text : "{$start}…",
            mb_strlen($start) + mb_strlen($end) < mb_strlen($text) => "{$start}…{$end}",
            default => $text,
        };
    }

    return $line;
}

/** Whole tokens from the start (or the end) of $text, at least CONTEXT_CHARS long. */
function contextTokens(string $text, bool $fromEnd): string
{
    $tokens = messageTokens($text);
    $kept = '';
    foreach ($fromEnd ? array_reverse($tokens) : $tokens as $token) {
        if (mb_strlen($kept) >= CONTEXT_CHARS) {
            break;
        }

        $kept = $fromEnd ? $token . $kept : $kept . $token;
    }

    return $kept;
}

/**
 * "Psalm memory +7.7 % (limit +5 %); issues +9 −3": notes and issue changes.
 *
 * @param array<string, mixed> $p
 */
function detailsTitle(array $p): string
{
    $title = $p['notes'];
    $i = $p['issues'] ?? null;
    if ($i !== null && ($i['added'] > 0 || $i['removed'] > 0)) {
        $title[] = "issues +{$i['added']} −{$i['removed']}";
    }

    return tableCell(implode('; ', $title));
}

/**
 * @param array<string, mixed> $summary result of compareAll() plus base_sha, head_sha and hot_files
 */
function renderReport(array $summary, ?string $runUrl): string
{
    $projects = $summary['projects'];
    uasort(
        $projects,
        static fn(array $a, array $b): int => VERDICT_ORDER[$a['verdict']] <=> VERDICT_ORDER[$b['verdict']],
    );

    $typesWord = typesWord($projects);
    $out = sprintf(
        "## %s Performance: %s%s%s\n\n",
        VERDICT_ICONS[$summary['verdict']],
        performanceWord($projects),
        $typesWord === null ? '' : " · Types: {$typesWord}",
        categoryHeading($projects),
    );
    $header = ['Project', 'Memory (MB)', 'RSS (MB)', 'Wall (s)', 'Issues', 'Weighted (types)', 'Taint'];
    $out .= '| ' . implode(' | ', $header) . " |\n|:--" . str_repeat('|--:', count($header) - 1) . "|\n";
    foreach ($projects as $name => $p) {
        $out .= '| ' . implode(' | ', [
            VERDICT_ICONS[$p['verdict']] . " {$name}",
            memoryCell($p),
            rssCell($p),
            wallCell($p),
            issuesCell($p),
            weightedCell($p),
            taintCell($p),
        ]) . " |\n";
    }

    $out .= totalRow($projects) ?? '';
    $out .= "\n" . TABLE_LEGEND . "\n" . renderHotFiles($summary['hot_files'])
        . renderCaps($summary['hot_files']['caps'] ?? [])
        . renderWork($summary['hot_files']['work'] ?? []);

    $footer = $summary['deps_changed']
        ? "\ncomposer.json changed in this PR, so head dependencies were re-resolved; "
            . "memory and time deltas are informational.\n"
        : '';
    $footer .= sprintf(
        "\n<sub>head %s · base %s (merge-base)%s</sub>\n",
        substr($summary['head_sha'], 0, 12),
        substr($summary['base_sha'], 0, 12),
        $runUrl === null ? '' : " · [workflow run]({$runUrl})",
    );

    return $out . appendDetails($projects, strlen($out) + strlen($footer)) . $footer;
}

/**
 * Details in table order while they fit the budgets; projects with the same verdict, notes and body share a block.
 * A note without anything to expand becomes a plain line.
 *
 * @param array<string, array<string, mixed>> $projects
 */
function appendDetails(array $projects, int $usedBytes): string
{
    $groups = [];
    foreach ($projects as $name => $p) {
        $body = detailsBody($p);
        $title = detailsTitle($p);
        if ($body === '' && $title === '') {
            continue;
        }

        $key = implode("\0", [$p['verdict'], $title, $body]);
        $groups[$key] ??= ['verdict' => $p['verdict'], 'title' => $title, 'body' => $body, 'names' => []];
        $groups[$key]['names'][] = $name;
    }

    $details = '';
    $omitted = 0;
    foreach ($groups as $g) {
        $summary = VERDICT_ICONS[$g['verdict']] . ' ' . implode(', ', $g['names'])
            . ($g['title'] === '' ? '' : ": {$g['title']}");
        $block = $g['body'] === ''
            ? "\n{$summary}\n\n"
            : "<details><summary>{$summary}</summary>\n\n{$g['body']}\n\n</details>\n";
        $fits = strlen($details) + strlen($block) <= DETAILS_BUDGET_BYTES
            && $usedBytes + strlen($details) + strlen($block) <= REPORT_MAX_BYTES - 1_000;
        if ($fits) {
            $details .= $block;
        } else {
            $omitted += count($g['names']);
        }
    }

    $note = $omitted > 0 ? "\n{$omitted} detail block(s) omitted for size; see summary.json in the artifact.\n" : '';

    return $details . $note;
}

/**
 * @param list<string> $args
 */
function runCompare(array $args): int
{
    $names = ['plan', 'in', 'base-sha', 'head-sha', 'deps-changed', 'out-md', 'out-json', 'run-url'];
    $options = parseOptions($args, $names);
    requireOptions($options, array_slice($names, 0, 7));
    $plan = readJsonFile($options['plan']);
    $summary = compareAll($plan, $options['in'], $options['deps-changed'] === '1');
    $summary += ['base_sha' => $options['base-sha'], 'head_sha' => $options['head-sha']];
    try {
        $summary['hot_files'] = collectHotFiles($plan, $options['in'], $summary['projects']);
    } catch (Throwable $e) {
        $summary['hot_files'] = ['failed' => $e->getMessage()]; // informational: never lose the report or the verdict
    }
    writeJsonFile($options['out-json'], ['schema' => 2] + $summary);
    if (file_put_contents($options['out-md'], renderReport($summary, $options['run-url'] ?? null)) === false) {
        throw new RuntimeException("cannot write {$options['out-md']}");
    }

    return 0;
}
