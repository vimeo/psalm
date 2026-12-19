<?php

declare(strict_types=1);

/** The spans are steps of one Psalm run, not calls between services */
const OTLP_SPAN_KIND_INTERNAL = 1;

/**
 * @param list<string> $args
 * @throws RuntimeException
 */
function runOtlp(array $args): int
{
    $options = parseOptions($args, ['profile', 'out', 'min-file-us']);
    requireOptions($options, ['profile', 'out']);
    $minFileUs = $options['min-file-us'] ?? '0';
    if (preg_match('/^\d+$/', $minFileUs) !== 1) {
        throw new RuntimeException('--min-file-us takes a number of microseconds');
    }

    $otlp = profileToOtlp(readProfile($options['profile']), (int) $minFileUs);
    writeJsonFile($options['out'], $otlp, false);
    echo count($otlp['resourceSpans'][0]['scopeSpans'][0]['spans']), " spans\n";

    return 0;
}

/**
 * The run a profile of `psalm --debug-performance=PATH` measured, as one OTLP/JSON trace
 * (https://opentelemetry.io/docs/specs/otlp/#json-protobuf-encoding).
 *
 * The run is the root span, with the totals, counts, taint, parser and caps figures as attributes. Below it are the
 * stages with their steps, and the worker pools with their workers. A file record goes under the file record, the
 * worker, the step or the stage of its process it lies in. Hot statements, hooks and plugins have no start time and
 * are left out.
 *
 * @param array<mixed> $profile
 * @return array{resourceSpans: list<array{
 *     resource: array<string, mixed>,
 *     scopeSpans: list<array{scope: array<string, string>, spans: list<array<string, mixed>>}>,
 * }>}
 * @throws RuntimeException when the profile has no env.start_unix_ns
 */
function profileToOtlp(array $profile, int $minFileUs): array
{
    $env = profileSection($profile, 'env');
    $startUnixNs = $env['start_unix_ns'] ?? null;
    if (!is_int($startUnixNs)) {
        throw new RuntimeException('the profile has no env.start_unix_ns: it was written by an older Psalm');
    }

    // Psalm writes env.traceparent only when it is a valid W3C trace context: the run joins that trace
    $traceparent = is_string($env['traceparent'] ?? null) ? explode('-', $env['traceparent']) : [];
    $traceId = $traceparent[1] ?? bin2hex(random_bytes(16));

    $spans = [];
    $add = static function (
        ?string $parentId,
        string $name,
        int $startUs,
        int $endUs,
        array $attributes,
    ) use (
        &$spans,
        $traceId,
        $startUnixNs,
    ): string {
        $spanId = bin2hex(random_bytes(8));
        $spans[] = [
            'traceId' => $traceId,
            'spanId' => $spanId,
            ...($parentId === null ? [] : ['parentSpanId' => $parentId]),
            'name' => $name,
            'kind' => OTLP_SPAN_KIND_INTERNAL,
            'startTimeUnixNano' => (string) ($startUnixNs + $startUs * 1_000),
            'endTimeUnixNano' => (string) ($startUnixNs + $endUs * 1_000),
            'attributes' => $attributes,
        ];

        return $spanId;
    };

    $caps = [];
    foreach (profileSection($profile, 'caps') as $cap) {
        if (is_array($cap) && is_string($cap['name'] ?? null)) {
            $caps[$cap['name']] = (int) ($cap['count'] ?? 0);
        }
    }

    // the totals count from the start of the first stage
    $totals = profileSection($profile, 'totals');
    $firstStage = profileSection($profile, 'stages')[0] ?? null;
    $rootStart = is_array($firstStage) ? (int) ($firstStage['start_us'] ?? 0) : 0;
    $root = $add($traceparent[2] ?? null, 'psalm', $rootStart, $rootStart + (int) ($totals['wall_us'] ?? 0), [
        ...otlpAttributes('psalm.', array_diff_key($totals, ['wall_us' => true])),
        ...otlpAttributes('psalm.counts.', profileSection($profile, 'counts')),
        ...otlpAttributes('psalm.taint.', profileSection($profile, 'taint')),
        ...otlpAttributes('psalm.parser.', profileSection($profile, 'parser')),
        ...otlpAttributes('psalm.caps.', $caps),
    ]);

    $timed = ['name' => true, 'start_us' => true, 'wall_us' => true];

    $stages = [];
    foreach (profileSection($profile, 'stages') as $stage) {
        if (is_array($stage)) {
            [$start, $end] = recordInterval($stage);
            $name = (string) ($stage['name'] ?? '');
            $attributes = otlpAttributes('psalm.', array_diff_key($stage, $timed));
            $stages[] = ['id' => $add($root, $name, $start, $end, $attributes), 'name' => $name, 'start' => $start,
                'end' => $end];
        }
    }

    $steps = [];
    foreach (profileSection($profile, 'steps') as $step) {
        if (is_array($step)) {
            [$start, $end] = recordInterval($step);
            $stageName = (string) ($step['stage'] ?? '');
            $stage = intervalAt(array_filter($stages, static fn(array $s): bool => $s['name'] === $stageName), $start);
            $attributes = otlpAttributes('psalm.', array_diff_key($step, $timed + ['stage' => true]));
            $steps[] = ['id' => $add($stage['id'] ?? $root, (string) ($step['name'] ?? ''), $start, $end, $attributes),
                'start' => $start, 'end' => $end];
        }
    }

    // a pool spans its init and run steps: the results of its workers are collected and merged during the run and
    // after it, so the end of the merge is not in the profile
    $workers = [];
    foreach (profileSection($profile, 'pools') as $pool) {
        if (!is_array($pool)) {
            continue;
        }

        $role = (string) ($pool['role'] ?? '');
        $start = (int) ($pool['start_us'] ?? 0);
        $end = $start + (int) ($pool['init_us'] ?? 0) + (int) ($pool['run_us'] ?? 0);
        $attributes = otlpAttributes(
            'psalm.',
            array_diff_key($pool, ['id' => true, 'role' => true, 'start_us' => true, 'workers' => true]),
        );
        $poolId = $add($root, 'pool.' . $role, $start, $end, $attributes);

        foreach (is_array($pool['workers'] ?? null) ? $pool['workers'] : [] as $worker) {
            if (!is_array($worker)) {
                continue;
            }

            $pid = (int) ($worker['pid'] ?? 0);
            $start = (int) ($worker['start_us'] ?? 0);
            $end = (int) ($worker['end_us'] ?? 0);
            $attributes = [
                ...otlpAttributes('', ['process.pid' => $pid]),
                ...otlpAttributes(
                    'psalm.',
                    array_diff_key($worker, ['pid' => true, 'start_us' => true, 'end_us' => true]),
                ),
            ];
            $workers[] = ['id' => $add($poolId, 'worker.' . $role, $start, $end, $attributes), 'pid' => $pid,
                'start' => $start, 'end' => $end];
        }
    }

    $filesByPid = [];
    foreach (profileSection($profile, 'files') as $file) {
        if (is_array($file) && (int) ($file['wall_us'] ?? 0) >= $minFileUs) {
            $filesByPid[(int) ($file['pid'] ?? 0)][] = $file;
        }
    }

    foreach ($filesByPid as $pid => $files) {
        // a process does one file at a time, so a record that starts before the last open one ends lies in it
        usort($files, static fn(array $a, array $b): int => [(int) ($a['start_us'] ?? 0), (int) ($b['wall_us'] ?? 0)]
            <=> [(int) ($b['start_us'] ?? 0), (int) ($a['wall_us'] ?? 0)]);
        $workersOfPid = array_filter($workers, static fn(array $w): bool => $w['pid'] === $pid);
        $open = [];
        foreach ($files as $file) {
            [$start, $end] = recordInterval($file);
            while ($open !== [] && $open[count($open) - 1]['end'] <= $start) {
                array_pop($open);
            }

            $parentId = $open === []
                ? (intervalAt($workersOfPid, $start) ?? intervalAt($steps, $start) ?? intervalAt($stages, $start))['id']
                    ?? $root
                : $open[count($open) - 1]['id'];
            $attributes = [
                ...otlpAttributes('', ['code.file.path' => (string) ($file['path'] ?? ''), 'process.pid' => $pid]),
                ...otlpAttributes(
                    'psalm.',
                    array_diff_key($file, ['op' => true, 'path' => true, 'pid' => true] + $timed),
                ),
            ];
            $open[] = ['id' => $add($parentId, (string) ($file['op'] ?? ''), $start, $end, $attributes), 'end' => $end];
        }
    }

    $version = is_string($env['psalm'] ?? null) ? $env['psalm'] : '';
    $resource = [
        ...otlpAttributes('', [
            'service.name' => 'psalm',
            'service.version' => $env['psalm'] ?? null,
            'process.pid' => $env['pid'] ?? null,
            'process.runtime.name' => 'php',
            'process.runtime.version' => $env['php'] ?? null,
        ]),
        ...otlpAttributes('psalm.env.', array_diff_key(
            $env,
            ['psalm' => true, 'php' => true, 'pid' => true, 'start_unix_ns' => true, 'traceparent' => true],
        )),
    ];

    return ['resourceSpans' => [[
        'resource' => ['attributes' => $resource],
        'scopeSpans' => [['scope' => ['name' => 'psalm', 'version' => $version], 'spans' => $spans]],
    ]]];
}

/**
 * @param array<mixed> $profile
 * @return array<mixed>
 */
function profileSection(array $profile, string $key): array
{
    return is_array($profile[$key] ?? null) ? $profile[$key] : [];
}

/**
 * @param array<mixed> $record
 * @return array{int, int} where it starts and ends, in microseconds from the start of the run
 */
function recordInterval(array $record): array
{
    $start = (int) ($record['start_us'] ?? 0);

    return [$start, $start + (int) ($record['wall_us'] ?? 0)];
}

/**
 * @template T of array{start: int, end: int}
 * @param array<T> $intervals in the order they started
 * @return ?T the one that started last of those $us lies in
 */
function intervalAt(array $intervals, int $us): ?array
{
    $found = null;
    foreach ($intervals as $interval) {
        if ($interval['start'] <= $us && $us <= $interval['end']) {
            $found = $interval;
        }
    }

    return $found;
}

/**
 * Attributes from the scalars and lists of strings of $values; a nested object adds its key to the prefix.
 *
 * @param array<mixed> $values
 * @return list<array{key: string, value: array<string, mixed>}>
 */
function otlpAttributes(string $prefix, array $values): array
{
    $attributes = [];
    foreach ($values as $key => $value) {
        $name = $prefix . $key;
        if (is_array($value) && !array_is_list($value)) {
            array_push($attributes, ...otlpAttributes($name . '.', $value));
        } elseif (is_array($value)) {
            if ($value === array_filter($value, 'is_string')) {
                $strings = array_map(static fn(string $s): array => ['stringValue' => $s], $value);
                $attributes[] = ['key' => $name, 'value' => ['arrayValue' => ['values' => $strings]]];
            }
        } elseif (is_bool($value)) {
            $attributes[] = ['key' => $name, 'value' => ['boolValue' => $value]];
        } elseif (is_int($value)) {
            // OTLP/JSON writes 64-bit integers as strings
            $attributes[] = ['key' => $name, 'value' => ['intValue' => (string) $value]];
        } elseif (is_float($value)) {
            $attributes[] = ['key' => $name, 'value' => ['doubleValue' => $value]];
        } elseif (is_string($value)) {
            $attributes[] = ['key' => $name, 'value' => ['stringValue' => $value]];
        }
    }

    return $attributes;
}
