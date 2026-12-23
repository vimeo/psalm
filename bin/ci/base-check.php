<?php

/**
 * Lists the test cases a pull request adds or changes that pass without its change to Psalm.
 *
 * Usage: php bin/ci/base-check.php <base-ref>
 *
 * Run it in a checkout of the pull request. It finds the provider cases and test methods that tests/ adds or
 * changes compared to <base-ref>, puts back src/, stubs/ and dictionaries/ of <base-ref>, and runs each of those
 * cases alone. The ones that pass are written to $GITHUB_STEP_SUMMARY (stdout without it) and annotated as
 * warnings: a case for a bug fix or a feature should fail there, while one guarding an edge case may pass on both.
 * A case that fails or errors there, for instance because it uses an API the pull request adds, isn't listed.
 *
 * It leaves the checkout changed and always exits 0, unless it is called wrongly.
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

if ($argc !== 2) {
    fwrite(STDERR, 'Usage: ' . $argv[0] . ' <base-ref>' . PHP_EOL);
    exit(1);
}

$base = $argv[1];
$source_paths = ['src', 'stubs', 'dictionaries'];
$max_cases = 200;
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';

/**
 * @param list<string> $command
 * @return array{int, string}
 */
$run = static function (array $command): array {
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if ($process === false) {
        return [-1, ''];
    }

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
};

/**
 * @param list<string> $arguments
 * @return list<string> the lines of the output
 */
$git = static function (array $arguments) use ($run): array {
    [$status, $output] = $run(['git', ...$arguments]);
    if ($status !== 0) {
        fwrite(STDERR, 'git ' . implode(' ', $arguments) . ' failed' . PHP_EOL);
        exit(1);
    }

    return array_values(array_filter(explode("\n", $output)));
};

/**
 * The provider cases (`'name' => [` in a `provide*` method) and test methods of a test file, with the line they
 * start on and their body without that line, so that a case that is only renamed keeps its body.
 *
 * @return array<string, array{line: int, body: string}> keyed by "provider@name" for cases and the name for methods
 */
$getCases = static function (string $code): array {
    $lines = explode("\n", $code);
    $cases = [];
    $method = '';

    for ($i = 0; isset($lines[$i]); $i++) {
        $line = $lines[$i];
        if (preg_match('/^    (?:(?:public|protected|private|static|final) )*function (\w+)\(/', $line, $matches)) {
            $method = $matches[1];
            if (!str_starts_with($method, 'test')) {
                continue;
            }

            $end = '    }';
            $key = $method;
        } elseif (str_starts_with($method, 'provide')
            && preg_match('/^( +)(yield )?\'([^\']+)\' => \[$/', $line, $matches)
        ) {
            $end = $matches[1] . ($matches[2] === '' ? '],' : '];');
            // a data-set name may be used by several providers of the file
            $key = $method . '@' . $matches[3];
        } else {
            continue;
        }

        $body = [];
        for ($j = $i + 1; isset($lines[$j]); $j++) {
            $body[] = $lines[$j];
            if (rtrim($lines[$j]) === $end) {
                break;
            }
        }

        $cases[$key] = ['line' => $i + 1, 'body' => implode("\n", $body)];
        // the lines of a case (`'assertions' => [`) are no cases of their own
        $i = $j;
    }

    return $cases;
};

/**
 * The test methods of the test class of a file that each of its providers gives its cases to
 *
 * @return array<string, list<string>>
 */
$getProviderTests = static function (string $file): array {
    $code = (string) file_get_contents($file);
    if (!preg_match('/^namespace ([\w\\\\]+);/m', $code, $namespace)
        || !preg_match('/^(?:(?:final|abstract|readonly) )*class (\w+)/m', $code, $class)
        || !class_exists($namespace[1] . '\\' . $class[1])
    ) {
        return [];
    }

    $tests = [];
    foreach ((new ReflectionClass($namespace[1] . '\\' . $class[1]))->getMethods() as $method) {
        $providers = array_map(
            static fn(ReflectionAttribute $attribute): mixed => $attribute->getArguments()[0] ?? null,
            $method->getAttributes(DataProvider::class),
        );
        preg_match_all('/@dataProvider\s+(\w+)/', (string) $method->getDocComment(), $matches);
        foreach ([...$providers, ...$matches[1]] as $provider) {
            if (is_string($provider)) {
                $tests[$provider][] = $method->getName();
            }
        }
    }

    return $tests;
};

$writeSummary = static function (string $markdown): void {
    $summary = getenv('GITHUB_STEP_SUMMARY');
    if ($summary !== false && $summary !== '') {
        file_put_contents($summary, $markdown, FILE_APPEND);
    } else {
        echo $markdown;
    }
};

if ($git(['diff', '--name-only', $base, 'HEAD', '--', ...$source_paths]) === []) {
    $writeSummary("No change to `src/`, `stubs/` or `dictionaries/`, so no test case to run on the base branch.\n");
    exit(0);
}

$selected = [];
foreach ($git(['diff', '--name-only', '--diff-filter=AM', $base, 'HEAD', '--', 'tests']) as $file) {
    if (!str_ends_with($file, 'Test.php') || str_starts_with($file, 'tests/fixtures/')) {
        continue;
    }

    [$status, $base_code] = $run(['git', 'show', $base . ':' . $file]);
    $base_cases = $status === 0 ? $getCases($base_code) : [];
    $base_bodies = array_flip(array_column($base_cases, 'body'));

    $provider_tests = $getProviderTests($file);

    foreach ($getCases((string) file_get_contents($file)) as $key => $case) {
        $unchanged = isset($base_cases[$key])
            ? $base_cases[$key]['body'] === $case['body']
            // only renamed
            : isset($base_bodies[$case['body']]);
        if ($unchanged) {
            continue;
        }

        [$provider, $name] = str_contains($key, '@') ? explode('@', $key, 2) : [null, $key];

        if ($provider === null) {
            $target = $file;
            $filter = '/::' . $name . '( with data set .*)?$/';
        } else {
            // TaintTest's valid and invalid cases run through the shards in tests/Taint, in both modes
            $target = $file === 'tests/TaintTest.php'
                && in_array($provider, ['providerValidCodeParse', 'providerInvalidCodeParse'], true)
                ? 'tests/Taint'
                : $file;
            $tests = $target === 'tests/Taint'
                ? [$provider === 'providerValidCodeParse' ? 'testValidCode\w*' : 'testInvalidCode\w*']
                : array_map(
                    static fn(string $test): string => preg_quote($test, '/'),
                    $provider_tests[$provider] ?? [],
                );
            // the data-set name as PHPUnit prints it, which a `#` or a `?` in it can't be given in `@name`
            $filter = $tests === []
                ? null
                : '/::(?:' . implode('|', $tests) . ') with data set "' . preg_quote($name, '/') . '"$/';
        }

        $selected[] = [
            'file' => $file,
            'key' => $name,
            'line' => $case['line'],
            'target' => $target,
            'filter' => $filter,
        ];
    }
}

if ($selected === []) {
    $writeSummary("The pull request adds or changes no test case.\n");
    exit(0);
}

// the source of the base branch: the files the pull request adds go away, the others get their old content
foreach ($git(['diff', '--name-only', '--diff-filter=A', $base, 'HEAD', '--', ...$source_paths]) as $added) {
    unlink($added);
}
foreach ($source_paths as $path) {
    if ($git(['ls-tree', '--name-only', $base, $path]) !== []) {
        $git(['checkout', $base, '--', $path]);
    }
}

$passing = [];
$not_run = [];
$log = tempnam(sys_get_temp_dir(), 'base-check');

foreach (array_slice($selected, 0, $max_cases) as $case) {
    if ($case['filter'] === null) {
        $not_run[] = $case;

        continue;
    }

    @unlink($log);
    $run([
        // a case may be for an analysis that fills the memory there, which would stop the runner; the tests lift
        // PHP's own memory_limit
        'sh',
        '-c',
        'ulimit -v 4194304; exec "$@"',
        'sh',
        PHP_BINARY,
        // or for one that never ends
        '-d',
        'max_execution_time=120',
        'vendor/bin/phpunit',
        $case['target'],
        '--filter',
        $case['filter'],
        '--no-progress',
        '--log-junit',
        $log,
    ]);

    $document = new DOMDocument();
    $suite = @$document->load($log) ? $document->getElementsByTagName('testsuite')->item(0) : null;
    $count = static fn(string $attribute): int => (int) $suite?->getAttribute($attribute);

    // an issue a valid case doesn't expect, or a crash, is an error rather than a failure
    if ($count('failures') > 0 || $count('errors') > 0) {
        continue;
    }

    if ($count('tests') === 0 || $count('skipped') > 0) {
        $not_run[] = $case;
    } else {
        $passing[] = $case;
    }
}

$describe = static fn(array $case): string => '`' . $case['key'] . '` in `'
    . $case['file'] . ':' . $case['line'] . '`';

$tested = min(count($selected), $max_cases);
$markdown = "### Test cases that pass on the base branch\n\n";
if ($passing === []) {
    $markdown .= "None: each of the $tested added or changed test cases fails or doesn't run without this pull"
        . " request's change to Psalm.\n";
} else {
    $markdown .= count($passing) . " of the $tested added or changed test cases pass without this pull request's"
        . ' change to Psalm. A case that guards an edge case may pass on both sides, but one for the fix or the'
        . " feature itself should fail there: check that it asserts the change.\n\n";
    foreach ($passing as $case) {
        $markdown .= '- ' . $describe($case) . "\n";
        echo '::warning file=' . $case['file'] . ',line=' . $case['line'] . ',title=Passes on the base branch::'
            . $case['key'] . " passes without this pull request's change to Psalm\n";
    }
}

if ($not_run !== []) {
    $markdown .= "\nDidn't run on the base branch (skipped, or no such case):\n\n";
    foreach ($not_run as $case) {
        $markdown .= '- ' . $describe($case) . "\n";
    }
}

if (count($selected) > $max_cases) {
    $markdown .= "\n" . (count($selected) - $max_cases) . " more cases weren't run.\n";
}

$writeSummary($markdown);
